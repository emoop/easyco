<?php

namespace App\Shipments;

use App\Hooks\HookEventContext;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Order;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\ShipmentState;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * COUR-3a.6 part E (courier-integration-design.md §15.16): an order REFUSED («Отказана» = `cancelled`) FROM `confirmed` while it has a LIVE voucher cancels
 * that voucher at the courier, AFTER the status change is committed.
 *
 * WHERE IT HOOKS: `order.status_changed`, which OrderStatusChanger fires through AfterCommit for EVERY path that changes a status (today the admin action
 * `cancel` is the only caller; any future service or API path through the changer is covered with no change here). The hook runs after the outermost commit,
 * so the courier call is never inside the order's transaction and its answer can never block or undo the status change: whatever happens here, the status
 * stays. Any exception is caught and only a closed code is logged.
 *
 * ONLY FROM `confirmed`. From `shipped` or `delivered` NOTHING is attempted at the courier and nothing is said: the parcel has left, a return is the
 * courier's matter, and BOX NOW has collected the money.
 *
 * WHO IS TOLD: a status change made by a staff member (the hook context carries the staff id) shows the result as a notification, with the same
 * sentences as the order block (VoucherMessages). A change with no staff (the system) only logs the closed code; no payload, ever.
 */
final class VoucherAutoCancel
{
    public function __construct(
        private readonly ShipmentRepository $shipments,
        private readonly ShipmentService $service,
    ) {}

    public static function register(): void
    {
        Hook::action('order.status_changed', static function (Order $order, ?OrderStatus $from, ?OrderStatus $to, HookEventContext $context): void {
            app(self::class)->handle($order, $from, $to, $context);
        });
    }

    public function handle(Order $order, ?OrderStatus $from, ?OrderStatus $to, HookEventContext $context): void
    {
        if ($from !== OrderStatus::CONFIRMED || $to !== OrderStatus::CANCELLED || $order->id() === null) {
            return;
        }

        $staffId = is_numeric($context->staffId) ? (int) $context->staffId : null;
        $live = null;

        try {
            $live = $this->shipments->findLiveByOrderId((string) $order->id());

            if ($live === null) {
                return;
            }

            // A voucher that is not `created` / `cancel_requested` (a request still running, or an unclear one) cannot be cancelled by us: the service
            // refuses it as `not_cancellable`, and the person is told to check it.
            $state = $live->state();
            $result = $this->service->cancel((string) $live->id(), $staffId);
        } catch (Throwable $e) {
            Log::warning('Voucher auto-cancel failed after an order refusal.', ['order_id' => $order->id(), 'code' => 'auto_cancel_exception', 'exception' => $e::class]);
            $this->tell($staffId, 'warning', (string) __('shipments.auto_cancel.failed'));

            return;
        }

        Log::info('Voucher auto-cancel after an order refusal.', ['order_id' => $order->id(), 'shipment_id' => $live->id(), 'state' => $state->value, 'result' => $result->kind, 'code' => $result->code]);

        [$level, $text] = VoucherMessages::forAutoCancel($result, $state === ShipmentState::REQUESTING || $state === ShipmentState::UNKNOWN, $live->carrierCode());
        $this->tell($staffId, $level, $text);
    }

    private function tell(?int $staffId, string $level, string $text): void
    {
        if ($staffId === null) {
            return;
        }

        $notice = Notification::make()->title($text);

        match ($level) {
            'success' => $notice->success(),
            'danger' => $notice->danger(),
            default => $notice->warning(),
        };

        $notice->send();
    }
}
