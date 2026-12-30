<?php

namespace App\Shipments;

use App\Couriers\PickupPointMatch;
use App\Orders\OrderPayments;
use App\Orders\PaymentMethodRules;
use App\Services\PhoneNumbers;
use EasyCo\Order\Order;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Shipping\Carrier\ParcelSpec;
use Illuminate\Support\Facades\DB;

/**
 * Order -> ShipmentDraft (courier-integration-design.md §15.3 D3). The ONE place that reads an order for a voucher. No network, no write.
 *
 *  - recipient: Order::recipientFullName(), the e-mail the order keeps for the recipient, the phone through PhoneNumbers (the same normalisation as the
 *    checkout): a number that is not valid, or is a fixed line, is refused (`phone_invalid`) before anything is attempted;
 *  - locker: the courier's own reference from the order's `order_pickup_points` snapshot row, which must be of THIS courier (a typed, described point has no row)
 *    AND still match the order's own delivery (PickupPointMatch): a leftover row of an order that was moved elsewhere is never trusted;
 *  - COD: the amount of the order's only PENDING, NON-VOIDED payment collected on delivery (not `total_minor`: order editing voids that payment and issues a new one);
 *    only voided ones, several live ones, or a settled one = `cod_state_unclear`. With no such payment the order is prepaid ONLY when a payment is settled or
 *    there is no payment row at all; an unpaid bank or online order is `cod_state_unclear`, never prepaid (PAY-2);
 *  - goods value (COUR-3a.6): the order's SUBTOTAL (Order::subtotal(), the «Items subtotal» row: price x quantity per line with the line's own discount,
 *    BEFORE an order-level discount such as a promo code, WITHOUT delivery). It is what BOX NOW shows as the parcel's item value; the amount the customer
 *    pays stays the COD payment (below); one parcel = one compartment of the size given; the weight is the order's all-or-nothing parcel weight
 *    (MEAS-1), or ParcelSpec::UNKNOWN_WEIGHT_FALLBACK_GRAMS when it is unknown (a placeholder the owner still confirms with BOX NOW).
 */
final class ShipmentRequestAssembler implements ShipmentDraftAssembler
{
    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly PaymentMethodRules $methodRules,
    ) {}

    /**
     * @param  array<string, mixed>  $sender  `sender_name`, `sender_phone`, `sender_email` (the sender profile; its settings page is COUR-3a.5)
     * @param  array<string, mixed>  $input  X2: the values of a courier's own panel (X3); this assembler is BOX NOW's and reads none of them
     *
     * @throws ShipmentRefusedException
     */
    public function assemble(Order $order, string $carrierCode, string $sizeCode, ?string $originRef, array $sender, string $prefix, array $input = []): ShipmentDraft
    {
        if (preg_match('/^[1-9][0-9]?$/D', $sizeCode) !== 1) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_BAD_SIZE);
        }

        $point = DB::table('order_pickup_points')->where('order_id', $order->id())->first(['carrier_code', 'external_ref', 'kind', 'settlement_name']);

        if ($point === null || (string) $point->carrier_code !== $carrierCode || $point->external_ref === null || trim((string) $point->external_ref) === '' || (string) $point->kind !== 'locker'
            || ! PickupPointMatch::matches($order->deliveryType()->value, $order->carrierCode(), $order->pickupPointReference(), (string) $point->carrier_code, (string) $point->external_ref)) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_NOT_A_LOCKER_ORDER);
        }

        $phone = PhoneNumbers::parse($order->phone(), $order->country());

        if ($phone === null || $phone->isFixedLine()) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_PHONE_INVALID);
        }

        $country = $order->country();
        $settlement = $this->text($point->settlement_name) ?? $this->text($order->settlement()) ?? $this->text($order->city());

        if ($country === null || $settlement === null) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_ORDER_INCOMPLETE);
        }

        return new ShipmentDraft(
            orderId: (string) $order->id(),
            orderRevision: $order->editRevision(),
            carrierCode: $carrierCode,
            currency: $order->currency()->code(),
            recipientName: $order->recipientFullName(),
            recipientPhone: $phone->e164(),
            recipientEmail: $order->recipientEmail() ?? $order->email(),
            countryCode: $country,
            settlement: $settlement,
            lockerRef: trim((string) $point->external_ref),
            codMinor: $this->codMinor((string) $order->id()),
            goodsValueMinor: max(0, $order->subtotal()->minorValue()),
            weightGrams: $order->parcelWeightGrams() ?? ParcelSpec::UNKNOWN_WEIGHT_FALLBACK_GRAMS,
            sizeCode: $sizeCode,
            originRef: $originRef,
            senderName: $this->text($sender['sender_name'] ?? null),
            senderPhone: $this->text($sender['sender_phone'] ?? null),
            senderEmail: $this->text($sender['sender_email'] ?? null),
            prefix: $prefix,
        );
    }

    /**
     * The collected amount in minor units, or null for a prepaid order. PUBLIC since COUR-3a.5 only so the order block can SHOW the amount the customer will
     * pay in BOX NOW's link from the very same rule (no second calculation, no behaviour change).
     *
     * @throws ShipmentRefusedException `cod_state_unclear`
     */
    public function codMinor(string $orderId): ?int
    {
        $payments = $this->payments->findByOrderId($orderId);
        $cod = array_values(array_filter($payments, fn ($payment): bool => $this->methodRules->collectedOnDelivery($payment->method())));

        if ($cod === []) {
            if ($payments === [] || OrderPayments::settled($payments) !== null) {
                return null;
            }

            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_COD_STATE_UNCLEAR);
        }

        // An order edit VOIDS the pending payment and issues a new one (PendingPaymentReissuer): a voided row is history, not a second payment. But an
        // order whose COD payments are ALL voided is not prepaid: the parcel may have to collect money, so it is unclear, never silently prepaid.
        $current = array_values(array_filter($cod, static fn ($payment): bool => ! $payment->isVoided()));

        if (count($current) !== 1 || $current[0]->status() !== PaymentStatus::PENDING || $current[0]->isSettled()) {
            throw new ShipmentRefusedException(ShipmentResult::REFUSAL_COD_STATE_UNCLEAR);
        }

        $payment = $current[0];

        return $payment->amount()->minorValue();
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
