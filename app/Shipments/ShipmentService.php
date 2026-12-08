<?php

namespace App\Shipments;

use App\Couriers\CourierDirectory;
use App\Couriers\CourierSecretUnreadableException;
use App\Couriers\CourierSettings;
use App\Hooks\AfterCommit;
use App\Hooks\HookEventContext;
use App\Services\ActivityLogger;
use App\Services\Exceptions\OrderTransitionRefusedException;
use App\Services\Exceptions\TrackingRecordRefusedException;
use App\Services\OrderStatusChanger;
use App\Services\OrderTrackingRecorder;
use DateTimeImmutable;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\ShipmentEventSource;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Exceptions\InvalidShipmentTransitionException;
use EasyCo\Shipments\Exceptions\ShipmentConflictException;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentSnapshot;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\LabelDocument;
use EasyCo\Shipping\Carrier\OutcomeStatus;
use EasyCo\Shipping\Carrier\ShipmentError;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Contracts\ShipmentVoucherGateway;
use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * THE SHIPMENTS SERVICE (courier-integration-design.md §15.4, §15.5, §15.13; COUR-3a.4): the orchestration between an order, the Shipments package
 * (the state machine and the store) and a courier's voucher gateway. It lives in app/ because the packages never import each other (rule 9).
 *
 * WHAT IT DOES, always in this order:
 *   create():  local checks (no row) -> ONE short transaction locks the order, refuses `order_not_confirmed` if it is no longer confirmed and `order_changed` if it was edited since it was read, and writes the
 *              attempt `requesting` with its request snapshot BEFORE the call -> the gateway is
 *              called ONCE, OUTSIDE any transaction, never retried here -> ONE transaction records the outcome through the aggregate's moves
 *              (created / failed / unknown) -> the order's tracking number -> hooks (after commit, ids and closed codes only).
 *   resolveUnknown():  ONE read lookup by our reference with the prefix stored with the shipment; found -> `created`; nothing found or a failed lookup -> the
 *              shipment is left exactly as it was. An `unknown` is NEVER turned into `failed` here.
 *   cancel():  one `:cancel` per parcel; `cancelled` only when EVERY parcel answered success.
 *   label():   the bytes of the courier's label for the whole request; nothing is stored (a label holds the recipient's name and phone).
 *
 * IT NEVER CHANGES AN ORDER'S STATUS. A cancel that ends in `cancelled` clears the order's tracking number (COUR-3a.6), but only when it is still THIS shipment's number. It checks nothing about a user: the caller
 * (the admin action, 3a.5) is what is authorised (ORDER_MANAGE), exactly like the other services here; `$staffId` is only recorded.
 *
 * NO PERSONAL DATA leaves this class: the stored snapshots, the hook payloads, the journal and the logs carry ids, amounts and closed codes only.
 */
final class ShipmentService
{
    public const SOURCE_CLICK = 'click';

    public const SOURCE_RESOLVED = 'resolved';

    private const LIVE_GUARD_TRIES = 3;

    /**
     * A `requesting` shipment may be recovered only after this long (resolveUnknown). The longest the first call can really take: one token request
     * (a read: connect 3 s, total 15 s, retried twice on a lost connection or 502/503/504 with 1 s and 3 s of waiting: at most ~49 s) + the create
     * (a write, 15 s, never retried) + after a 401 a second token (~49 s) and one resend (15 s) = ~128 s. 300 s is more than twice that.
     */
    public const REQUESTING_STALE_AFTER_SECONDS = 300;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ShipmentRepository $shipments,
        private readonly ShipmentRequestAssembler $assembler,
        private readonly OrderStatusChanger $statusChanger,
        private readonly OrderTrackingRecorder $tracking,
        private readonly CourierDirectory $couriers,
        private readonly CourierSettings $settings,
        private readonly ActivityLogger $journal,
        private readonly Container $container,
        /** X2: picks the assembler per courier; null = the container's (the core's assembler unless a module provides one). */
        private readonly ?ShipmentAssemblers $assemblers = null,
    ) {}

    // ---- create ---------------------------------------------------------------------------------------------------------------------------------

    /**
     * @param  string  $sizeCode  the compartment size of the one parcel (BOX NOW: "1", "2" or "3")
     * @param  ?string  $originRef  the courier's id of the sender's warehouse, chosen by the caller
     * @param  array<string, mixed>  $sender  `sender_name`, `sender_phone`, `sender_email` (the sender profile; its settings page is COUR-3a.5)
     * @param  array<string, mixed>  $input  X2/X3: the values of the courier's own order-block panel, handed to its assembler; [] for BOX NOW
     */
    public function create(string $orderId, string $carrierCode, string $sizeCode, ?string $originRef = null, array $sender = [], ?int $staffId = null, array $input = []): ShipmentResult
    {
        $result = $this->attemptCreate($orderId, $carrierCode, $sizeCode, $originRef, $sender, $staffId, $input);

        // COUR-fix-1: a refusal is never silent. ONE line with the carrier, the order id and the closed reason: no credential, no name, no phone, no courier text.
        if ($result->isRefused()) {
            Log::warning('Shipment create refused.', ['carrier' => $carrierCode, 'order_id' => $orderId, 'reason' => $result->code]);
        }

        return $result;
    }

    /** @param  array<string, mixed>  $sender @param  array<string, mixed>  $input */
    private function attemptCreate(string $orderId, string $carrierCode, string $sizeCode, ?string $originRef, array $sender, ?int $staffId, array $input): ShipmentResult
    {
        try {
            $live = $this->shipments->findLiveByOrderId($orderId);

            if ($live !== null) {
                return ShipmentResult::refused(ShipmentResult::REFUSAL_ALREADY_LIVE, $live);
            }

            $order = $this->orders->findById($orderId) ?? throw new ShipmentRefusedException(ShipmentResult::REFUSAL_ORDER_NOT_FOUND);

            // Design Q1 (§15.5): a voucher is created only while the order is `confirmed`. Nothing here moves the status.
            if (! self::statusAllowsVoucher($order->status())) {
                throw new ShipmentRefusedException(ShipmentResult::REFUSAL_ORDER_NOT_CONFIRMED);
            }

            // R9, the SAME check ship() runs: a bank-transfer order with no settled payment gets no voucher either.
            try {
                $this->statusChanger->assertPaymentAllowsShipping($orderId);
            } catch (OrderTransitionRefusedException) {
                throw new ShipmentRefusedException(ShipmentResult::REFUSAL_BANK_TRANSFER_UNPAID);
            }

            [$gateway, $credentials] = $this->courier($carrierCode);

            $prefix = (string) ($this->couriers->option($carrierCode, 'order_number_prefix') ?? '');
            $draft = ($this->assemblers ?? $this->container->make(ShipmentAssemblers::class))->assemble($order, $carrierCode, $sizeCode, $originRef, $sender, $prefix, $input);

            // A request that cannot even be built (a value over its limit) is a refusal BEFORE a row exists.
            $draft->toRequest($this->shipments->nextAttemptFor($orderId));
        } catch (ShipmentRefusedException $e) {
            return ShipmentResult::refused($e->reason);
        } catch (InvalidCarrierDataException) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_ORDER_INCOMPLETE);
        }

        // ONE short transaction: the attempt row, in `requesting`, with its request snapshot, BEFORE the network call.
        $shipment = $this->openAttempt($draft, $staffId);

        if ($shipment instanceof ShipmentResult) {
            return $shipment;
        }

        // Outside any transaction, ONCE. Whatever it throws (it should not) may have reached the courier: unknown, never a retry.
        try {
            $outcome = $gateway->create($draft->toRequest($shipment->attempt()), $credentials);
        } catch (Throwable) {
            $outcome = ShipmentOutcome::unknown('gateway_exception');
        }

        return $this->recordCreate($shipment, $outcome, $staffId);
    }

    private function openAttempt(PreparedShipment $draft, ?int $staffId): Shipment|ShipmentResult
    {
        for ($try = 0; $try < self::LIVE_GUARD_TRIES; $try++) {
            try {
                return DB::transaction(function () use ($draft, $staffId): Shipment {
                    // The order's row lock FIRST, the one an edit and a status change take: either they see this live attempt, or this sees what they wrote.
                    $row = DB::table('orders')->where('id', $draft->orderId())->lockForUpdate()->first(['edit_revision', 'status']);

                    // The status again, by create()'s own rule: the order may have been refused («Отказана») while the draft was being built.
                    if ($row !== null && ! self::statusAllowsVoucher(OrderStatus::tryFrom((string) $row->status))) {
                        throw new ShipmentRefusedException(ShipmentResult::REFUSAL_ORDER_NOT_CONFIRMED);
                    }

                    if ($row === null || (int) $row->edit_revision !== $draft->orderRevision()) {
                        throw new ShipmentRefusedException(ShipmentResult::REFUSAL_ORDER_CHANGED);
                    }

                    $attempt = $this->shipments->nextAttemptFor($draft->orderId());
                    $shipment = Shipment::request($draft->orderId(), $attempt, $draft->carrierCode(), $draft->toSpec($attempt), $staffId, $this->now());
                    $this->shipments->save($shipment);

                    return $shipment;
                });
            } catch (ShipmentRefusedException $e) {
                return ShipmentResult::refused($e->reason);
            } catch (ShipmentConflictException $e) {
                if ($e->reason === ShipmentConflictException::LIVE_EXISTS) {
                    return ShipmentResult::refused(ShipmentResult::REFUSAL_ALREADY_LIVE, $this->shipments->findLiveByOrderId($draft->orderId()));
                }

                if ($e->reason !== ShipmentConflictException::ATTEMPT_TAKEN) {
                    throw $e;
                }
                // ATTEMPT_TAKEN: another writer took the number between the read and the insert; read it again.
            }
        }

        return ShipmentResult::refused(ShipmentResult::REFUSAL_ALREADY_LIVE, $this->shipments->findLiveByOrderId($draft->orderId()));
    }

    /** Design Q1 (§15.5): THE one rule for which order status gets a voucher. */
    private static function statusAllowsVoucher(?OrderStatus $status): bool
    {
        return $status === OrderStatus::CONFIRMED;
    }

    private function recordCreate(Shipment $shipment, ShipmentOutcome $outcome, ?int $staffId): ShipmentResult
    {
        $at = $this->now();
        $response = $this->responseSnapshot($outcome);

        try {
            DB::transaction(function () use ($shipment, $outcome, $at, $response, $staffId): void {
                match (true) {
                    $outcome->status === OutcomeStatus::OK && $outcome->shipment !== null => $this->moveToCreated($shipment, $outcome, $at, $response, $staffId),
                    $outcome->status === OutcomeStatus::FAILED => $shipment->markFailed($this->code($outcome), $at, $response, ShipmentEventSource::SYSTEM, $staffId),
                    default => $shipment->markUnknown($this->code($outcome), $at, $response, ShipmentEventSource::SYSTEM, $staffId),
                };

                $this->shipments->save($shipment);
                $this->fireOutcomeHook($shipment, self::SOURCE_CLICK);
            });
        } catch (ShipmentConflictException) {
            // The voucher may exist at the courier but we cannot store its id (taken by another shipment): it is NOT lost, it is unknown.
            return $this->recordConflictAsUnknown((string) $shipment->id(), $at, $response, $staffId);
        }

        $this->journalState($shipment, ShipmentState::REQUESTING);

        return match ($shipment->state()) {
            ShipmentState::CREATED => ShipmentResult::created($shipment, $this->recordTracking($shipment)),
            ShipmentState::FAILED => ShipmentResult::failed($shipment, (string) $shipment->errorCode()),
            default => ShipmentResult::unknown($shipment, (string) $shipment->errorCode()),
        };
    }

    /** @param array<string, mixed> $response */
    private function moveToCreated(Shipment $shipment, ShipmentOutcome $outcome, DateTimeImmutable $at, array $response, ?int $staffId): void
    {
        $created = $outcome->shipment;
        $answer = [];

        foreach (array_values($outcome->parcelIds) as $index => $parcelId) {
            $answer[] = new CreatedParcel($index + 1, $parcelId, $parcelId);
        }

        try {
            $shipment->markCreated($created->externalId, $created->trackingNumber, $answer, $at, $response, ShipmentEventSource::SYSTEM, $staffId);
        } catch (InvalidShipmentTransitionException) {
            // The courier answered with another number of parcels than we asked for: it created something we cannot match. Staff look at it.
            $shipment->markUnknown(ShipmentError::UNKNOWN_OUTCOME, $at, $response + ['note' => 'parcel_count_mismatch'], ShipmentEventSource::SYSTEM, $staffId);
        }
    }

    /** @param array<string, mixed> $response */
    private function recordConflictAsUnknown(string $shipmentId, DateTimeImmutable $at, array $response, ?int $staffId): ShipmentResult
    {
        $fresh = $this->shipments->findById($shipmentId);

        if ($fresh === null || $fresh->state() !== ShipmentState::REQUESTING) {
            throw new \LogicException('A shipment that was requesting could not be reloaded.');
        }

        DB::transaction(function () use ($fresh, $at, $response, $staffId): void {
            $fresh->markUnknown(ShipmentError::UNKNOWN_OUTCOME, $at, $response + ['note' => 'courier_id_conflict'], ShipmentEventSource::SYSTEM, $staffId);
            $this->shipments->save($fresh);
            $this->fireOutcomeHook($fresh, self::SOURCE_CLICK);
        });

        return ShipmentResult::unknown($fresh, ShipmentError::UNKNOWN_OUTCOME);
    }

    // ---- resolve an unknown -------------------------------------------------------------------------------------------------------------------

    /**
     * ONE read lookup by our reference, with the prefix stored in the shipment's request snapshot (NOT the current setting). Found and not cancelled ->
     * `created` (the move `resolveCreated`, recorded as staff: a person asked for it). A `requesting` shipment older than REQUESTING_STALE_AFTER_SECONDS is first
     * moved to `unknown` (closed code `unknown_outcome`, note `stale_requesting`, source staff) and then looked up exactly the same way; a younger one is
     * refused as `still_requesting` and nothing is called. Nothing found, a failed lookup, or an answer we cannot match to
     * our parcels -> the shipment is left as it was: no state change, no new history row (the aggregate has no move for it and the table's CHECK
     * lists none), only a log line with the shipment id and a closed code. The `parcel_ids` a P410 answer left in the snapshot are a hint, never a result.
     */
    public function resolveUnknown(string $shipmentId, ?int $staffId = null): ShipmentResult
    {
        $shipment = $this->shipments->findById($shipmentId);

        if ($shipment === null) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_SHIPMENT_NOT_FOUND);
        }

        if ($shipment->state() === ShipmentState::REQUESTING) {
            // The courier may have answered while recording failed or the process died. Only a shipment old enough that its first call cannot still be running.
            $since = $shipment->updatedAt() ?? $shipment->createdAt();

            if ($since === null || $this->now() < $since->modify('+'.self::REQUESTING_STALE_AFTER_SECONDS.' seconds')) {
                return ShipmentResult::refused(ShipmentResult::REFUSAL_STILL_REQUESTING, $shipment);
            }
        } elseif ($shipment->state() !== ShipmentState::UNKNOWN) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_NOT_UNKNOWN, $shipment);
        }

        try {
            [$gateway, $credentials] = $this->courier($shipment->carrierCode());
        } catch (ShipmentRefusedException $e) {
            return ShipmentResult::refused($e->reason, $shipment);
        }

        if ($shipment->state() === ShipmentState::REQUESTING) {
            try {
                DB::transaction(function () use ($shipment, $staffId): void {
                    $shipment->markUnknown(ShipmentError::UNKNOWN_OUTCOME, $this->now(), ['note' => 'stale_requesting'], ShipmentEventSource::STAFF, $staffId);
                    $this->shipments->save($shipment);
                    $this->fireOutcomeHook($shipment, self::SOURCE_RESOLVED);
                });
            } catch (ShipmentConflictException) {
                // Someone else moved it meanwhile (the slow first call finished): look at what it is now, call nothing.
                $fresh = $this->shipments->findById($shipmentId) ?? $shipment;

                return ShipmentResult::refused($fresh->state() === ShipmentState::UNKNOWN ? ShipmentResult::REFUSAL_STILL_REQUESTING : ShipmentResult::REFUSAL_NOT_UNKNOWN, $fresh);
            }

            $this->journalState($shipment, ShipmentState::REQUESTING);
        }

        try {
            $outcome = $gateway->findByReference($shipment->reference(), $credentials, $this->storedPrefix($shipment));
        } catch (Throwable) {
            $outcome = ShipmentOutcome::unknown('gateway_exception');
        }

        $ids = $outcome->parcelIds;

        if (! $outcome->isOk() || $ids === [] || count($ids) !== $shipment->parcelCount()) {
            $code = ! $outcome->isOk() ? $this->code($outcome) : ($ids === [] ? 'not_found' : 'parcel_count_mismatch');
            Log::info('Shipment lookup left the shipment unknown.', ['shipment_id' => $shipment->id(), 'carrier' => $shipment->carrierCode(), 'code' => $code]);

            return ShipmentResult::of(ShipmentResult::STILL_UNKNOWN, $shipment, $code);
        }

        $at = $this->now();
        $answer = [];

        foreach (array_values($ids) as $index => $parcelId) {
            $answer[] = new CreatedParcel($index + 1, $parcelId, $parcelId);
        }

        try {
            DB::transaction(function () use ($shipment, $ids, $answer, $at, $outcome, $staffId): void {
                // The request id is not in a lookup answer: the first parcel id stands in as `external_id` (§15.4).
                $shipment->resolveCreated($ids[0], $ids[0], $answer, $at, $staffId, $this->responseSnapshot($outcome) + ['resolved_by' => 'lookup']);
                $this->shipments->save($shipment);
                $this->fireOutcomeHook($shipment, self::SOURCE_RESOLVED);
            });
        } catch (ShipmentConflictException) {
            return ShipmentResult::of(ShipmentResult::STILL_UNKNOWN, $this->shipments->findById($shipmentId) ?? $shipment, 'conflict');
        }

        $this->journalState($shipment, ShipmentState::UNKNOWN);

        return ShipmentResult::created($shipment, $this->recordTracking($shipment));
    }

    // ---- cancel -------------------------------------------------------------------------------------------------------------------------------

    /**
     * created | cancel_requested -> cancel_requested -> cancelled, one `:cancel` per parcel. The state moves only on what the courier answered:
     *   - EVERY parcel answered success -> `cancelled` (through cancel_requested when it was `created`), hook `shipment.cancelled`;
     *   - some parcel succeeded or an answer was lost (unknown) -> `cancel_requested` (a later call asks again; cancelling twice is harmless at the courier);
     *   - EVERY parcel was refused (cannot_cancel, ...) -> nothing changes, the closed code is returned.
     * When it ends in `cancelled` the order's tracking number is cleared in the same transaction (source `shipment_cancelled`) if it still equals this shipment's
     * number; `cancel_requested` leaves it. A repeat on a cancelled shipment is a no-op.
     */
    public function cancel(string $shipmentId, ?int $staffId = null): ShipmentResult
    {
        $shipment = $this->shipments->findById($shipmentId);

        if ($shipment === null) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_SHIPMENT_NOT_FOUND);
        }

        if ($shipment->state() === ShipmentState::CANCELLED) {
            return ShipmentResult::of(ShipmentResult::ALREADY_CANCELLED, $shipment);
        }

        if (! in_array($shipment->state(), [ShipmentState::CREATED, ShipmentState::CANCEL_REQUESTED], true)) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_NOT_CANCELLABLE, $shipment);
        }

        $parcelIds = array_map(static fn ($parcel): ?string => $parcel->externalParcelId, $shipment->parcels());

        if (in_array(null, $parcelIds, true)) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_NOT_CANCELLABLE, $shipment);
        }

        try {
            [$gateway, $credentials] = $this->courier($shipment->carrierCode());
        } catch (ShipmentRefusedException $e) {
            return ShipmentResult::refused($e->reason, $shipment);
        }

        $ok = 0;
        $lost = 0;
        $code = null;

        foreach ($parcelIds as $parcelId) {
            try {
                $outcome = $gateway->cancel((string) $parcelId, $credentials);
            } catch (Throwable) {
                $outcome = ShipmentOutcome::unknown('gateway_exception');
            }

            if ($outcome->isOk()) {
                $ok++;
            } else {
                $code ??= $this->code($outcome);
                $lost += $outcome->status === OutcomeStatus::UNKNOWN ? 1 : 0;
            }
        }

        $from = $shipment->state();
        $at = $this->now();

        if ($ok === count($parcelIds)) {
            DB::transaction(function () use ($shipment, $at, $staffId, $from): void {
                if ($from === ShipmentState::CREATED) {
                    $shipment->requestCancel($at, $staffId);
                }

                $shipment->markCancelled($at, $staffId);
                $this->shipments->save($shipment);
                $this->clearTrackingOf($shipment, $at);
                AfterCommit::fire('shipment.cancelled', ShipmentSnapshot::of($shipment), HookEventContext::fromShipmentEvent($this->lastEvent($shipment)));
            });
            $this->journalState($shipment, $from);

            return ShipmentResult::of(ShipmentResult::CANCELLED, $shipment);
        }

        if ($ok === 0 && $lost === 0) {
            // A clear refusal of every parcel: nothing happened at the courier, so nothing is written.
            Log::info('Shipment cancel refused.', ['shipment_id' => $shipment->id(), 'carrier' => $shipment->carrierCode(), 'code' => $code]);

            return ShipmentResult::of(ShipmentResult::CANCEL_REFUSED, $shipment, $code);
        }

        if ($from === ShipmentState::CREATED) {
            DB::transaction(function () use ($shipment, $at, $staffId): void {
                $shipment->requestCancel($at, $staffId);
                $this->shipments->save($shipment);
            });
            $this->journalState($shipment, $from);
        }

        Log::info('Shipment cancel is partial or unanswered.', ['shipment_id' => $shipment->id(), 'carrier' => $shipment->carrierCode(), 'code' => $code]);

        return ShipmentResult::of(ShipmentResult::CANCEL_PENDING, $shipment, $code);
    }

    // ---- label --------------------------------------------------------------------------------------------------------------------------------

    /** The label of the whole voucher (all parcels), fetched with the prefix stored in the shipment. Nothing is stored. `label_unavailable` when it is not ready. */
    public function label(string $shipmentId, string $format = 'pdf'): ShipmentResult
    {
        $shipment = $this->shipments->findById($shipmentId);

        if ($shipment === null) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_SHIPMENT_NOT_FOUND);
        }

        if ($shipment->state() !== ShipmentState::CREATED) {
            return ShipmentResult::refused(ShipmentResult::REFUSAL_NOT_CREATED, $shipment);
        }

        try {
            [$gateway, $credentials] = $this->courier($shipment->carrierCode());
        } catch (ShipmentRefusedException $e) {
            return ShipmentResult::refused($e->reason, $shipment);
        }

        try {
            $outcome = $gateway->labelForReference($shipment->reference(), $credentials, $format, $this->storedPrefix($shipment));
        } catch (Throwable) {
            return ShipmentResult::labelUnavailable(ShipmentError::LABEL_UNAVAILABLE);
        }

        $label = $outcome->isOk() && $outcome->label !== null ? $this->checkedLabel($shipment->carrierCode(), $outcome->label) : null;

        if ($outcome->isOk() && $outcome->label !== null && $label === null) {
            // a link that points anywhere but at the courier's own host: refused, and the link is not kept
            return ShipmentResult::labelUnavailable(ShipmentError::LABEL_UNAVAILABLE);
        }

        return $label !== null
            ? ShipmentResult::label($label)
            : ShipmentResult::labelUnavailable($this->code($outcome, ShipmentError::LABEL_UNAVAILABLE));
    }

    // ---- internals ----------------------------------------------------------------------------------------------------------------------------

    /** @return array{0: ShipmentVoucherGateway, 1: CourierCredentials} @throws ShipmentRefusedException */
    private function courier(string $code): array
    {
        $descriptor = $this->couriers->descriptor($code);
        $key = CarrierRegistration::vouchersKey($code);

        if ($descriptor === null || ! $this->couriers->isEnabled($code) || ! $this->container->bound($key)) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_COURIER_NOT_READY);
        }

        $gateway = $this->container->make($key);

        if (! $gateway instanceof ShipmentVoucherGateway) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_COURIER_NOT_READY);
        }

        try {
            return [$gateway, $this->settings->credentials($descriptor)];
        } catch (CourierSecretUnreadableException) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_NOT_CONFIGURED);
        }
    }

    /**
     * module_api 1.3: bytes pass as they are. A LINK passes only when its host is one of the courier's allowed hosts for the stored environment (no user, no other
     * port, no look-alike); an `http` link is upgraded to `https` then, and only then. The link is rebuilt from its checked parts, never logged, never stored.
     */
    private function checkedLabel(string $courier, LabelDocument $label): ?LabelDocument
    {
        if (! $label->isLink()) {
            return $label;
        }

        $parts = parse_url((string) $label->url);

        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = $parts['port'] ?? null;

        if (! in_array($scheme, ['http', 'https'], true) || ($port !== null && $port !== ($scheme === 'https' ? 443 : 80))) {
            return null;
        }

        $host = strtolower($parts['host']);

        if (! in_array($host, $this->couriers->allowedHosts($courier), true)) {
            return null;
        }

        return LabelDocument::link('https://'.$host.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''));
    }

    /** The prefix the shipment was created with, from its OWN snapshot: a later change of the setting never reaches an old shipment. */
    private function storedPrefix(Shipment $shipment): string
    {
        $prefix = $shipment->requestSnapshot()['order_number_prefix'] ?? '';

        return is_string($prefix) ? $prefix : '';
    }

    /** The closed code of an outcome, as the aggregate stores it (`[a-z0-9_]`). */
    private function code(ShipmentOutcome $outcome, string $fallback = ShipmentError::UNKNOWN_OUTCOME): string
    {
        $code = (string) $outcome->errorCode;

        return preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 ? $code : $fallback;
    }

    /**
     * What may be stored of the answer: the gateway's own whitelist (ids, status, BOX NOW's error code and field names) plus the short courier code.
     *
     * @return array<string, mixed>
     */
    private function responseSnapshot(ShipmentOutcome $outcome): array
    {
        return $outcome->responseSnapshot + ($outcome->courierCode !== null ? ['courier_code' => $outcome->courierCode] : []);
    }

    /** The order's tracking number, through the one recorder. A refusal (the order moved on to a status that no longer takes it) never undoes the voucher. */
    private function recordTracking(Shipment $shipment): bool
    {
        try {
            $this->tracking->record($shipment->orderId(), $shipment->trackingNumber(), OrderTrackingRecorder::SOURCE_SHIPMENT_CREATED, $this->now(), (string) $shipment->id());

            return true;
        } catch (TrackingRecordRefusedException) {
            return false;
        }
    }

    /**
     * COUR-3a.6: the cancelled voucher's number leaves the order, through the one recorder (history row + `order.tracking_recorded`). ONLY when the order's
     * current number is exactly this shipment's: a different number typed by hand is never wiped. Inside the cancel's own transaction, never inside a courier call.
     */
    private function clearTrackingOf(Shipment $shipment, DateTimeImmutable $at): void
    {
        $number = $shipment->trackingNumber();
        $current = DB::table('orders')->where('id', $shipment->orderId())->value('tracking_number');

        if ($number === null || $number === '' || $current === null || (string) $current !== $number) {
            return;
        }

        $this->tracking->record($shipment->orderId(), null, OrderTrackingRecorder::SOURCE_SHIPMENT_CANCELLED, $at, (string) $shipment->id());
    }

    /** `shipment.created` / `shipment.creation_failed`, queued for AFTER the outermost commit; ids and closed codes only (§15.13.3 R2, R6). */
    private function fireOutcomeHook(Shipment $shipment, string $source): void
    {
        $context = HookEventContext::fromShipmentEvent($this->lastEvent($shipment));
        $snapshot = ShipmentSnapshot::of($shipment);

        if ($shipment->state() === ShipmentState::CREATED) {
            AfterCommit::fire('shipment.created', $snapshot, $source, $context);

            return;
        }

        AfterCommit::fire('shipment.creation_failed', $snapshot, $shipment->state()->value, $source, $context);
    }

    private function lastEvent(Shipment $shipment): \EasyCo\Shipments\ShipmentEvent
    {
        $events = $shipment->recordedEvents();

        return $events[array_key_last($events)];
    }

    private function journalState(Shipment $shipment, ShipmentState $from): void
    {
        $this->journal->logFieldChanged('shipment', (string) $shipment->id(), 'state', $from->value, $shipment->state()->value);
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface(now());
    }
}
