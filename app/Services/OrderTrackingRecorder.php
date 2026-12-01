<?php

namespace App\Services;

use App\Couriers\CourierDirectory;
use App\Couriers\TrackingLinks;
use App\Enums\OrderEventType;
use App\Hooks\AfterCommit;
use App\Hooks\HookEventContext;
use App\Services\Exceptions\TrackingRecordRefusedException;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONLY WRITER of `orders.tracking_number` (courier-integration-design.md §15.7, §15.13.4; order-editing-design.md §3 E6, amended).
 *
 * The column is outside the Order aggregate (as it always was: it was added for E6 and only ever read). In ONE transaction this sets or clears
 * the number under the order's row lock and appends ONE `TRACKING_RECORDED` event; after the commit it fires `order.tracking_recorded`
 * (through AfterCommit, with the HookEventContext of that very row).
 *
 * WHAT IS ALLOWED, by order status:
 *   - a SET, or a manual EDIT, or a clear that is not a voucher cancel: only while `placed`, `confirmed` or `shipped`; refused in `delivered`, `cancelled`, `refunded`;
 *   - ONE EXCEPTION, a CLEAR with the source `shipment_cancelled` (a voucher was cancelled at the courier): accepted in EVERY status, because an order may
 *     be cancelled FIRST and its voucher cancelled afterwards, and the number of a cancelled voucher must leave the order whatever the order's status.
 *   - writing the value the order already has is NO CHANGE: no write, no event, no hook (false is returned).
 *
 * SOURCES: `manual` (typed by staff; the number must match [A-Za-z0-9-]{4,40}), `shipment_created` (a number from a courier), `shipment_cancelled` (a clear).
 * The two shipment sources are for the shipments service (`shipment_created` on a create, `shipment_cancelled` when a voucher ends in `cancelled`, COUR-3a.6).
 *
 * NO PERMISSION CHECK, like every service here: the action that calls this is what is authorised (ORDER_MANAGE).
 */
final class OrderTrackingRecorder
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_SHIPMENT_CREATED = 'shipment_created';

    public const SOURCE_SHIPMENT_CANCELLED = 'shipment_cancelled';

    public const SOURCES = [self::SOURCE_MANUAL, self::SOURCE_SHIPMENT_CREATED, self::SOURCE_SHIPMENT_CANCELLED];

    /** What staff may type: letters, digits and hyphens, 4 to 40. */
    public const MANUAL_PATTERN = '/^[A-Za-z0-9-]{4,40}$/D';

    /** The longest number a courier gives (the column holds 255; a sane bound). */
    private const MAX_LENGTH = 100;

    /** The statuses in which a set / manual edit is allowed. */
    public const WRITABLE_STATUSES = ['placed', 'confirmed', 'shipped'];

    public function __construct(
        private readonly OrderEventRecorder $events,
        private readonly TrackingLinks $links,
        private readonly CourierDirectory $couriers,
    ) {}

    /** Would a SET be allowed in this status? (The admin action is offered only then.) */
    public static function allowsSetIn(string $status): bool
    {
        return in_array($status, self::WRITABLE_STATUSES, true);
    }

    /**
     * @param  ?string  $number  the new number; null (or blank) clears it
     * @return bool true when the number changed (an event was written and the hook queued); false for "the same value again"
     *
     * @throws InvalidArgumentException an unknown source, or a source that does not fit the value (programming errors)
     * @throws TrackingRecordRefusedException the order is missing, its status does not allow the write, or a typed number does not match the pattern
     */
    public function record(string $orderId, ?string $number, string $source, DateTimeImmutable $occurredAt, ?string $shipmentId = null): bool
    {
        if (! in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('OrderTrackingRecorder: unknown source "'.$source.'".');
        }

        $number = $number === null || trim($number) === '' ? null : trim($number);

        if ($source === self::SOURCE_SHIPMENT_CANCELLED && $number !== null) {
            throw new InvalidArgumentException('OrderTrackingRecorder: a cancelled voucher only clears the number.');
        }

        if ($source === self::SOURCE_SHIPMENT_CREATED && $number === null) {
            throw new InvalidArgumentException('OrderTrackingRecorder: a created voucher carries its number.');
        }

        if ($number !== null) {
            $valid = $source === self::SOURCE_MANUAL
                ? preg_match(self::MANUAL_PATTERN, $number) === 1
                : mb_strlen($number) <= self::MAX_LENGTH && preg_match('/[\x00-\x1F\x7F]/', $number) !== 1;

            if (! $valid) {
                throw TrackingRecordRefusedException::numberInvalid();
            }
        }

        $done = DB::transaction(function () use ($orderId, $number, $source, $occurredAt): ?array {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first(['id', 'status', 'tracking_number', 'carrier_code']);

            if ($order === null) {
                throw TrackingRecordRefusedException::orderNotFound($orderId);
            }

            $previous = $order->tracking_number === null || $order->tracking_number === '' ? null : (string) $order->tracking_number;

            if ($previous === $number) {
                return null;
            }

            $clearsAVoucher = $number === null && $source === self::SOURCE_SHIPMENT_CANCELLED;

            if (! $clearsAVoucher && ! self::allowsSetIn((string) $order->status)) {
                throw TrackingRecordRefusedException::statusNotAllowed((string) $order->status);
            }

            DB::table('orders')->where('id', $orderId)->update(['tracking_number' => $number, 'updated_at' => now()]);

            $storedCourier = $order->carrier_code === null ? null : (string) $order->carrier_code;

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
