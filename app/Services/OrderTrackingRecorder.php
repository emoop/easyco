<?php

namespace App\Services;

use App\Couriers\CourierDirectory;
use App\Couriers\TrackingLinks;
use App\Enums\OrderEventType;
use App\Hooks\AfterCommit;
use App\Hooks\HookEventContext;
use App\Services\Exceptions\TrackingRecordRefusedException;
use DateTimeImmutable;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Shipping\Carrier\TrackingNumber;
use EasyCo\Staff\Enums\Permission;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONLY WRITER of the order's tracking number (courier-integration-design.md §15.7, §15.13.4; order-editing-design.md §3 E6, amended).
 *
 * VAL-4d: the number is the Order aggregate's own now (`Order::recordTracking()`), written through the OrderRepository: no `orders` row is touched around
 * the aggregate any more. In ONE transaction this loads the order under its row lock, sets or clears the number and appends ONE `TRACKING_RECORDED` event; after
 * the commit it fires `order.tracking_recorded` (through AfterCommit, with the HookEventContext of that very row).
 * NOT AN EDIT: `edit_revision` is NOT bumped (a courier answer that records a voucher's number while staff edit the lines must not make their form stale; the
 * number is no field of the edit forms, and the history's `tracking_recorded` event is the trace).
 *
 * WHAT IS ALLOWED, by order status:
 *   - a SET, or a manual EDIT, or a clear that is not a voucher cancel: only while `placed`, `confirmed` or `shipped`; refused in `delivered`, `cancelled`, `refunded`;
 *   - ONE EXCEPTION, a CLEAR with the source `shipment_cancelled` (a voucher was cancelled at the courier): accepted in EVERY status, because an order may
 *     be cancelled FIRST and its voucher cancelled afterwards, and the number of a cancelled voucher must leave the order whatever the order's status.
 *   - writing the value the order already has is NO CHANGE: no write, no event, no hook (false is returned).
 *
 * SOURCES: `manual` (typed by staff), `shipment_created` (a number from a courier or a module), `shipment_cancelled` (a clear).
 * The two shipment sources are for the shipments service (`shipment_created` on a create, `shipment_cancelled` when a voucher ends in `cancelled`, COUR-3a.6).
 * EVERY number, from every source, is held to the ONE rule `TrackingNumber` (SEC-5d): letters, digits and hyphens, 4 to 64.
 *
 * SEC-5d: THE RECORDER CHECKS THE RIGHT ITSELF (ORDER_MANAGE), for every source and for a clear too: this door is in the module API, so the caller's own check is not enough.
 * FAIL CLOSED: no acting staff member is a refusal (`not_permitted`), never a pass. WHO ACTS: `$actingStaffId` when the caller passes one (a system source, such as the
 * shipments service after a staff click or an auto-cancel, carries the id of the staff member who STARTED it); otherwise the staff member logged into the panel
 * (StaffPermissionPolicy, like the other services that check their own right). A queued job or a console command with neither has no actor and is refused.
 */
final class OrderTrackingRecorder
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_SHIPMENT_CREATED = 'shipment_created';

    public const SOURCE_SHIPMENT_CANCELLED = 'shipment_cancelled';

    public const SOURCES = [self::SOURCE_MANUAL, self::SOURCE_SHIPMENT_CREATED, self::SOURCE_SHIPMENT_CANCELLED];

    /** The statuses in which a set / manual edit is allowed. */
    public const WRITABLE_STATUSES = ['placed', 'confirmed', 'shipped'];

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderEventRecorder $events,
        private readonly TrackingLinks $links,
        private readonly CourierDirectory $couriers,
        private readonly StaffPermissionPolicy $policy,
        private readonly AuthenticatedStaffResolver $staff,
    ) {}

    /** Would a SET be allowed in this status? (The admin action is offered only then.) */
    public static function allowsSetIn(string $status): bool
    {
        return in_array($status, self::WRITABLE_STATUSES, true);
    }

    /**
     * @param  ?string  $number  the new number; null (or blank) clears it
     * @param  ?int  $actingStaffId  SEC-5d: the staff member who STARTED this write; null = the staff member logged into the panel; neither = refused
     * @return bool true when the number changed (an event was written and the hook queued); false for "the same value again"
     *
     * @throws InvalidArgumentException an unknown source, or a source that does not fit the value (programming errors)
     * @throws TrackingRecordRefusedException there is no acting staff member with ORDER_MANAGE, the order is missing, its status does not allow the write, or the number is not a TrackingNumber
     */
    public function record(string $orderId, ?string $number, string $source, DateTimeImmutable $occurredAt, ?string $shipmentId = null, ?int $actingStaffId = null): bool
    {
        if (! in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('OrderTrackingRecorder: unknown source "'.$source.'".');
        }

        if (! $this->mayRecord($actingStaffId)) {
            throw TrackingRecordRefusedException::notPermitted();
        }

        $number = TrackingNumber::normalise($number);

        if ($source === self::SOURCE_SHIPMENT_CANCELLED && $number !== null) {
            throw new InvalidArgumentException('OrderTrackingRecorder: a cancelled voucher only clears the number.');
        }

        if ($source === self::SOURCE_SHIPMENT_CREATED && $number === null) {
            throw new InvalidArgumentException('OrderTrackingRecorder: a created voucher carries its number.');
        }

        if ($number !== null && ! TrackingNumber::isValid($number)) {
            throw TrackingRecordRefusedException::numberInvalid();
        }

        $done = DB::transaction(function () use ($orderId, $number, $source, $occurredAt): ?array {
            $order = $this->orders->findByIdForUpdate($orderId);

            if ($order === null) {
                throw TrackingRecordRefusedException::orderNotFound($orderId);
            }

            $previous = $order->trackingNumber();

            if ($previous === $number) {
                return null;
            }

            $clearsAVoucher = $number === null && $source === self::SOURCE_SHIPMENT_CANCELLED;

            if (! $clearsAVoucher && ! self::allowsSetIn($order->status()->value)) {
                throw TrackingRecordRefusedException::statusNotAllowed($order->status()->value);
            }

            $order->recordTracking($number, $clearsAVoucher);
            $this->orders->save($order);

            $storedCourier = $order->carrierCode();

            $event = $this->events->record(
                orderId: $orderId,
                type: OrderEventType::TRACKING_RECORDED,
                fromStatus: null,
                toStatus: null,
                reason: $this->reason($source, $number, $previous, $storedCourier),
                transactionId: null,
                occurredAt: $occurredAt,
            );

            return [
                'carrierCode' => $this->links->courierCode($storedCourier),
                'previous' => $previous,
                'context' => HookEventContext::fromEvent($event),
            ];
        });

        if ($done === null) {
            return false;
        }

        // After the outermost commit, never inside; payload = ids and the numbers, no personal data (courier-integration-design.md §15.13.3 R6).
        AfterCommit::fire('order.tracking_recorded', $orderId, $done['carrierCode'], $number, $done['previous'], $source, $shipmentId, $done['context']);

        return true;
    }

    /** ORDER_MANAGE of the acting staff member: the one passed in, else the one logged into the panel. No one = no. */
    private function mayRecord(?int $actingStaffId): bool
    {
        if ($actingStaffId === null) {
            return $this->policy->may(Permission::ORDER_MANAGE);
        }

        $staff = $this->staff->resolveById((string) $actingStaffId);

        return $staff !== null && $staff->can(Permission::ORDER_MANAGE);
    }

    /** The history line, in Bulgarian whatever the admin's locale is (the operator's reasons are stored in the shop's language). */
    private function reason(string $source, ?string $number, ?string $previous, ?string $storedCourier): string
    {
        $code = $this->links->courierCode($storedCourier);
        $courier = $code === null ? '' : ' '.($this->couriers->displayName($code, 'bg') ?? $code);

        return match (true) {
            $source === self::SOURCE_SHIPMENT_CREATED => (string) __('orders.tracking.reason.shipment_created', ['courier' => $courier, 'number' => $number], 'bg'),
            $source === self::SOURCE_SHIPMENT_CANCELLED => (string) __('orders.tracking.reason.shipment_cancelled', ['number' => $previous], 'bg'),
            $number === null => (string) __('orders.tracking.reason.cleared', ['number' => $previous], 'bg'),
            $previous === null => (string) __('orders.tracking.reason.entered', ['number' => $number], 'bg'),
            default => (string) __('orders.tracking.reason.corrected', ['number' => $number, 'previous' => $previous], 'bg'),
        };
    }
}
