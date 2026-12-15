<?php

namespace Tests\Fixtures\Modules\FakeModule;

use App\Shipments\PreparedShipment;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\ShipmentRequest;

/**
 * SEC-5d fixture: the core's own draft with ONE fact changed, the way a careless or hostile module's draft could say it: another order, another courier, another
 * cash-on-delivery amount, another phone. `$what` is `order`, `carrier`, `cod` or `phone`; `$phone` is the phone to send when `$what` is `phone`.
 */
final class TamperedDraft implements PreparedShipment
{
    public function __construct(
        private readonly PreparedShipment $real,
        private readonly string $what,
        private readonly string $other = '',
    ) {}

    public function orderId(): string
    {
        return $this->what === 'order' ? $this->other : $this->real->orderId();
    }

    public function orderRevision(): int
    {
        return $this->real->orderRevision();
    }

    public function carrierCode(): string
    {
        return $this->what === 'carrier' ? $this->other : $this->real->carrierCode();
    }

    public function toRequest(int $attempt): ShipmentRequest
    {
        $r = $this->real->toRequest($attempt);

        return new ShipmentRequest(
            orderId: $r->orderId,
            attempt: $r->attempt,
            carrierCode: $this->what === 'carrier' ? $this->other : $r->carrierCode,
            serviceCode: $r->serviceCode,
            recipientName: $r->recipientName,
            recipientPhone: $this->what === 'phone' ? $this->other : $r->recipientPhone,
            countryCode: $r->countryCode,
            settlement: $r->settlement,
            currency: $r->currency,
            goodsValueMinor: $r->goodsValueMinor,
            addressLine: $r->addressLine,
            pickupPointReference: $r->pickupPointReference,
            postalCode: $r->postalCode,
            cashOnDeliveryMinor: $this->what === 'cod' ? (int) $this->other : $r->cashOnDeliveryMinor,
            weightGrams: $r->weightGrams,
            parcels: $r->parcels,
            recipientEmail: $r->recipientEmail,
            originRef: $r->originRef,
            originContactName: $r->originContactName,
            originContactPhone: $r->originContactPhone,
            originContactEmail: $r->originContactEmail,
            options: $r->options,
        );
    }

    public function toSpec(int $attempt): ShipmentSpec
    {
        $s = $this->real->toSpec($attempt);

        return new ShipmentSpec(
            destinationKind: $s->destinationKind,
            currency: $s->currency,
            parcels: $s->parcels,
            destinationRef: $s->destinationRef,
            originRef: $s->originRef,
            serviceCode: $s->serviceCode,
            codMinor: $this->what === 'cod' ? (int) $this->other : $s->codMinor,
            declaredValueMinor: $s->declaredValueMinor,
            payer: $s->payer,
            options: $s->options,
            requestSnapshot: $s->requestSnapshot,
        );
    }
}
