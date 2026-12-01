<?php

namespace EasyCo\Shipping\Carrier;

use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;
use EasyCo\Shipping\ShippingCode;

/**
 * Everything a carrier needs to create ONE shipment and its label
 * (shipping-domain-design.md §6). Unlike ShippingContext this DOES carry the
 * recipient — a waybill cannot be written without one.
 *
 * THE IDEMPOTENCY REFERENCE. Every request carries one, built from the order id
 * and an attempt number: "<orderId>-<attempt>" (e.g. "49-1"; a '#' would break a URL path, and BOX NOW takes the reference in the path of the
 * order's labels). It exists so that a retried call
 * (a timeout whose answer was lost, a double click, a queue retry) can never
 * create two paid shipments with the courier. See ShipmentGateway for the
 * obligation this puts on every implementation. A new attempt number is a
 * deliberate new shipment (the first was cancelled or lost), chosen by the
 * merchant's action, never by an automatic retry.
 *
 * Delivery is EITHER to an office (pickupPointReference given, no street) OR to
 * an address (addressLine given, no pickup point) — both or neither is refused.
 */
final class ShipmentRequest
{
    public const MAX_REFERENCE_LENGTH = 64;

    public readonly string $idempotencyReference;

    public function __construct(
        public readonly string $orderId,
        public readonly int $attempt,
        public readonly string $carrierCode,
        public readonly string $serviceCode,
        // The recipient's FULL name (first + last): the caller passes Order::recipientFullName(); a courier label has one name line
        // (checkout form v2, section 2.3). The Shipping package imports nothing from Order, so it takes the string.
        public readonly string $recipientName,
        public readonly string $recipientPhone,
        public readonly string $countryCode,
        public readonly string $settlement,
        public readonly string $currency,
        public readonly int $goodsValueMinor,
        public readonly ?string $addressLine = null,
        public readonly ?string $pickupPointReference = null,
        public readonly ?string $postalCode = null,
        public readonly ?int $cashOnDeliveryMinor = null,
        public readonly ?int $weightGrams = null,
        // COUR-3a.3, additive (courier-integration-design.md §15.3 D4): every member below has a default, so the old constructor calls stay valid.
        /** @var list<ParcelSpec> one entry per parcel; empty = one parcel of `weightGrams` */
        public readonly array $parcels = [],
        public readonly ?string $recipientEmail = null,
        /** The courier's id of the sender's warehouse / origin. */
        public readonly ?string $originRef = null,
        public readonly ?string $originContactName = null,
        public readonly ?string $originContactPhone = null,
        public readonly ?string $originContactEmail = null,
        /** @var array<string, mixed> courier-neutral options (e.g. `allow_return`); NEVER personal data */
        public readonly array $options = [],
    ) {
        $class = self::class;

        CarrierValue::nonEmpty($class, 'orderId', $orderId, 40);

        if ($attempt < 1) {
            throw InvalidCarrierDataException::field($class, 'attempt', 'must be at least 1');
        }

        if (! ShippingCode::isValid($carrierCode)) {
            throw InvalidCarrierDataException::field($class, 'carrierCode', 'must be a valid carrier code');
        }

        CarrierValue::nonEmpty($class, 'serviceCode', $serviceCode, 64);
        CarrierValue::nonEmpty($class, 'recipientName', $recipientName);
        CarrierValue::nonEmpty($class, 'recipientPhone', $recipientPhone, 32);
        CarrierValue::country($class, 'countryCode', $countryCode);
        CarrierValue::nonEmpty($class, 'settlement', $settlement);
        CarrierValue::currency($class, 'currency', $currency);
        CarrierValue::nonNegative($class, 'goodsValueMinor', $goodsValueMinor);
        CarrierValue::nonNegativeOrNull($class, 'cashOnDeliveryMinor', $cashOnDeliveryMinor);
        CarrierValue::nonNegativeOrNull($class, 'weightGrams', $weightGrams);

        $hasAddress = $addressLine !== null && trim($addressLine) !== '';
        $hasPoint = $pickupPointReference !== null && trim($pickupPointReference) !== '';

        if ($hasAddress === $hasPoint) {
            throw InvalidCarrierDataException::field($class, 'addressLine/pickupPointReference', 'must be exactly one of the two');
        }

        foreach ($parcels as $parcel) {
            if (! $parcel instanceof ParcelSpec) {
                throw InvalidCarrierDataException::field($class, 'parcels', 'must hold ParcelSpec objects only');
            }
        }

        $this->idempotencyReference = $orderId.'-'.$attempt;

        if (strlen($this->idempotencyReference) > self::MAX_REFERENCE_LENGTH) {
            throw InvalidCarrierDataException::field($class, 'idempotencyReference', 'must not be longer than '.self::MAX_REFERENCE_LENGTH.' characters');
        }
    }

    public function isPickupPoint(): bool
    {
        return $this->pickupPointReference !== null && trim($this->pickupPointReference) !== '';
    }
}
