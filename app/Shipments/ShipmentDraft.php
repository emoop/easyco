<?php

namespace App\Shipments;

use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentPayer;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\ParcelSpec;
use EasyCo\Shipping\Carrier\ShipmentRequest;

/**
 * Everything one voucher request needs, read from the order ONCE (courier-integration-design.md §15.3 D3). It lives in memory for the length of one
 * create() call: it holds the recipient's name, phone and e-mail, so it is never stored, never logged and never serialised. What IS stored is the
 * snapshot it makes (amounts, ids, the prefix: no contact field) and the spec of the shipment row.
 */
final class ShipmentDraft implements PreparedShipment
{
    public const SERVICE_CODE = 'locker';

    public function __construct(
        public readonly string $orderId,
        /** The order's edit_revision when it was read for this draft: the attempt is opened only while it is still the order's (`order_changed`). */
        public readonly int $orderRevision,
        public readonly string $carrierCode,
        public readonly string $currency,
        public readonly string $recipientName,
        public readonly string $recipientPhone,
        public readonly ?string $recipientEmail,
        public readonly string $countryCode,
        public readonly string $settlement,
        public readonly string $lockerRef,
        /** The order's single pending cash-on-delivery amount in minor units; null = prepaid. */
        public readonly ?int $codMinor,
        public readonly int $goodsValueMinor,
        public readonly int $weightGrams,
        public readonly string $sizeCode,
        public readonly ?string $originRef,
        public readonly ?string $senderName,
        public readonly ?string $senderPhone,
        public readonly ?string $senderEmail,
        /** The courier's order-number prefix AS IT IS NOW; the shipment keeps it in its snapshot from then on. */
        public readonly string $prefix,
    ) {}

    public function orderId(): string
    {
        return $this->orderId;
    }

    public function orderRevision(): int
    {
        return $this->orderRevision;
    }

    public function carrierCode(): string
    {
        return $this->carrierCode;
    }

    public function reference(int $attempt): string
    {
        return $this->orderId.'-'.$attempt;
    }

    /** What BOX NOW is sent as `orderNumber`: the prefix + our reference. */
    public function orderNumber(int $attempt): string
    {
        return $this->prefix.$this->reference($attempt);
    }

    /** The `invoiceValue` as sent (not an insurance value): the collected amount for a COD parcel, 0 for a prepaid one. */
    public function declaredValueMinor(): int
    {
        return $this->codMinor ?? 0;
    }

    public function toRequest(int $attempt): ShipmentRequest
    {
        return new ShipmentRequest(
            orderId: $this->orderId,
            attempt: $attempt,
            carrierCode: $this->carrierCode,
            serviceCode: self::SERVICE_CODE,
            recipientName: $this->recipientName,
            recipientPhone: $this->recipientPhone,
            countryCode: $this->countryCode,
            settlement: $this->settlement,
            currency: $this->currency,
            goodsValueMinor: $this->goodsValueMinor,
            pickupPointReference: $this->lockerRef,
            cashOnDeliveryMinor: $this->codMinor,
            weightGrams: $this->weightGrams,
            parcels: [new ParcelSpec($this->weightGrams, $this->sizeCode)],
            recipientEmail: $this->recipientEmail,
            originRef: $this->originRef,
            originContactName: $this->senderName,
            originContactPhone: $this->senderPhone,
            originContactEmail: $this->senderEmail,
            options: ['order_number_prefix' => $this->prefix],
        );
    }

    /** The shipment row's spec. NO contact field anywhere in it. */
    public function toSpec(int $attempt): ShipmentSpec
    {
        return new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER,
            currency: $this->currency,
            parcels: [new ShipmentParcelSpec($this->weightGrams, (int) $this->sizeCode)],
            destinationRef: $this->lockerRef,
            originRef: $this->originRef,
            serviceCode: self::SERVICE_CODE,
            codMinor: $this->codMinor,
            declaredValueMinor: $this->declaredValueMinor(),
            payer: ShipmentPayer::SENDER,
            options: ['size_codes' => [(int) $this->sizeCode], 'order_number_prefix' => $this->prefix],
            requestSnapshot: $this->requestSnapshot($attempt),
        );
    }

    /**
     * Saved BEFORE the network call (§15.3 D1): the courier, the size, the prefix and the full order number, the amounts. No name, phone, e-mail or token.
     *
     * @return array<string, mixed>
     */
    public function requestSnapshot(int $attempt): array
    {
        return [
            'courier' => $this->carrierCode,
            'reference' => $this->reference($attempt),
            'order_number_prefix' => $this->prefix,
            'order_number' => $this->orderNumber($attempt),
            'size_code' => $this->sizeCode,
            'currency' => $this->currency,
            'cod_minor' => $this->codMinor,
            'declared_value_minor' => $this->declaredValueMinor(),
            'goods_value_minor' => $this->goodsValueMinor,
            'weight_grams' => $this->weightGrams,
            'destination_ref' => $this->lockerRef,
            'origin_ref' => $this->originRef,
        ];
    }
}
