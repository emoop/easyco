<?php

namespace App\Http\Controllers\Admin;

use App\Couriers\CourierDirectory;
use App\Couriers\WaybillRules;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use App\Shipments\VoucherMessages;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipping\Carrier\CallKind;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use EasyCo\Shipping\Carrier\ShipmentError;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * COUR-3a.7: the courier's label of an order's voucher, shown IN THE BROWSER (a new tab, `Content-Disposition: inline`) so it can be printed straight away.
 * Behind the panel's login and `staff.can:order_manage` (the same permission as the block's buttons), throttled by the `voucher-label` limiter.
 *
 * module_api 1.3: a courier whose label lives on its own page gives a LINK instead of bytes. The service has already checked it (an allowed host of the courier, https);
 * the browser is sent to it (302, a new tab), and the link is not logged, not stored, not cached.
 *
 * NOTHING IS STORED: the bytes are fetched from the courier on every request (ShipmentService::label()) and never written, cached or logged (a label holds
 * the recipient's name and phone). Nothing in our data changes: no order status, no shipment state.
 *
 * A new tab cannot show a Filament notification, so every refusal is a small localized HTML page with the sentences of the voucher block
 * (`shipments.reason.*`): 404 no such order, 409 nothing to print now (no created voucher, label not ready), 502 the courier or its answer failed. Never a 500.
 */
final class VoucherLabelController
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ShipmentRepository $shipments,
        private readonly ShipmentService $service,
        private readonly WaybillRules $rules,
        private readonly CarrierRegistry $carriers,
        private readonly CourierDirectory $couriers,
    ) {}

    public function __invoke(string $order): Response
    {
        try {
            return $this->label($order);
        } catch (Throwable $e) {
            // the class only, never report($e): a courier or database exception can carry the recipient's name or phone in its message
            Log::error('Voucher label failed.', ['exception' => $e::class]);

            return $this->refuse(ShipmentResult::labelUnavailable(ShipmentError::LABEL_UNAVAILABLE), 502);
        }
    }

    /** @var string|null the courier of the order being printed, for the words of a refusal */
    private ?string $courierName = null;

    private function label(string $orderId): Response
    {
        $found = ctype_digit($orderId) ? $this->orders->findById($orderId) : null;

        if ($found === null) {
            return $this->refuse(ShipmentResult::refused(ShipmentResult::REFUSAL_ORDER_NOT_FOUND), 404);
        }

        $this->courierName = $this->couriers->canonicalCode($found->carrierCode());

        // The LIVE shipment of THIS order only (the URL names no shipment, so another order's cannot be asked for).
        $shipment = $this->shipments->findLiveByOrderId($orderId);

        if ($shipment === null || $shipment->state() !== ShipmentState::CREATED) {
            return $this->refuse(ShipmentResult::refused(ShipmentResult::REFUSAL_NOT_CREATED), 409);
        }

        // COUR-4c: the SHIPMENT's courier, whatever the order says now and whatever the courier's mode: it must be usable and print labels.
        $courier = $shipment->carrierCode();
        $this->courierName = $courier;

        if ($this->rules->unavailableReason($courier) !== null || $this->carriers->find($courier)?->provides(CarrierCapability::LABEL) !== true) {
            return $this->refuse(ShipmentResult::refused(ShipmentResult::REFUSAL_COURIER_NOT_READY), 409);
        }

        $result = $this->service->label((string) $shipment->id());

        if ($result->kind !== ShipmentResult::LABEL || $result->label === null) {
            $notReady = $result->isRefused() || $result->code === ShipmentError::LABEL_UNAVAILABLE;

            return $this->refuse($result, $notReady ? 409 : 502);
        }

        if ($result->label->isLink()) {
            return new Response('', 302, [
                'Location' => (string) $result->label->url,
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $bytes = $result->label->pdf;

        if (! str_starts_with($bytes, '%PDF-') || strlen($bytes) > CallKind::ADMIN->maxResponseBytes()) {
            return $this->refuse(ShipmentResult::labelUnavailable(ShipmentError::LABEL_UNAVAILABLE), 502);
        }

        $name = preg_replace('/[^A-Za-z0-9-]/', '', (string) $shipment->trackingNumber());

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.($name === '' || $name === null ? 'label' : $name).'.pdf"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function refuse(ShipmentResult $result, int $status): Response
    {
        // the closed code only: never the bytes, a courier's text, a name or a phone
        Log::info('Voucher label not shown.', ['code' => $result->code ?? $result->kind]);

        return new Response(view('admin.voucher-label-refused', ['message' => VoucherMessages::forResult($result, $this->courierName)])->render(), $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
