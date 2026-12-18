<?php

namespace App\Shipments;

use App\Couriers\CourierDirectory;
use App\Services\PhoneNumbers;
use EasyCo\Order\Order;
use EasyCo\Shipping\Carrier\ShipmentRequest;

/**
 * SEC-5d (module boundary): THE DOOR through which every draft a module's assembler returns passes, in ShipmentService::create(), BEFORE any lock, row or
 * courier call. A draft is the module's own object; whatever it says about the order is a claim, and the core checks the four facts that decide WHICH
 * parcel is created for WHOM and for HOW MUCH against its own reading of the order:
 *
 *   order    the draft is for the order that was clicked (and the order the core read for it);
 *   carrier  the draft's courier is the courier the click asked for, compared as canonical codes (CourierDirectory::canonicalCode), in the draft and in the request it builds;
 *   COD      the amount to collect in the request AND in the stored spec is exactly CollectOnDelivery's amount for the order (null = prepaid), in the order's currency;
 *   phone    the request's recipient phone is the order's own phone: both go through PhoneNumbers::parse() with the order's country (the SAME rule the core's assembler
 *            uses) and must be the same E.164 number, so a module may format the number its courier wants (national or international) but may not send another one.
 *            The order's own phone must itself be a valid mobile (`phone_invalid`, as the core's assembler refuses it).
 *
 * The request is built ONCE here, for the attempt number the service will use, and returned: the service sends exactly the request that was verified.
 * A mismatch is a ShipmentRefusedException with a closed reason (ShipmentResult::REFUSAL_DRAFT_*); nothing is locked, written or called.
 * The module's panel input (`$voucherInput`) is still the module's: this class is about what the core decides, not what the module's form held.
 */
final class ShipmentDraftVerifier
{
    public function __construct(
        private readonly CourierDirectory $couriers,
        private readonly CollectOnDelivery $cod,
    ) {}

    /**
     * @param  string  $clickedOrderId  the order of the click (the one ShipmentService::create() was asked for)
     * @param  string  $clickedCarrier  the courier of the click
     * @param  int  $attempt  the attempt number the request will carry
     * @return ShipmentRequest the verified request for $attempt
     *
     * @throws ShipmentRefusedException
     */
    public function verify(PreparedShipment $draft, Order $order, string $clickedOrderId, string $clickedCarrier, int $attempt): ShipmentRequest
    {
        if ($draft->orderId() !== $clickedOrderId || (string) $order->id() !== $clickedOrderId) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_DRAFT_ORDER_MISMATCH);
        }

        $request = $draft->toRequest($attempt);
        $spec = $draft->toSpec($attempt);

        if ($request->orderId !== $clickedOrderId) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_DRAFT_ORDER_MISMATCH);
        }

        $expectedCarrier = $this->canonical($clickedCarrier);

        if ($this->canonical($draft->carrierCode()) !== $expectedCarrier || $this->canonical($request->carrierCode) !== $expectedCarrier) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_DRAFT_CARRIER_MISMATCH);
        }

        // The core's own rule for the amount; it may itself refuse (`cod_state_unclear`), and that refusal is the answer.
        $expectedCod = $this->cod->minor($clickedOrderId);
        $currency = $order->currency()->code();

        if ($request->cashOnDeliveryMinor !== $expectedCod || $spec->codMinor !== $expectedCod || $request->currency !== $currency || $spec->currency !== $currency) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_DRAFT_COD_MISMATCH);
        }

        $own = PhoneNumbers::parse($order->phone(), $order->country());

        if ($own === null || $own->isFixedLine()) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_PHONE_INVALID);
        }

        $sent = PhoneNumbers::parse($request->recipientPhone, $order->country());

        if ($sent === null || $sent->e164() !== $own->e164()) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_DRAFT_PHONE_MISMATCH);
        }

        return $request;
    }

    private function canonical(string $code): string
    {
        return strtolower((string) $this->couriers->canonicalCode($code));
    }
}
