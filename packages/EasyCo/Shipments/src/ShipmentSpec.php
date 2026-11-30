<?php

namespace EasyCo\Shipments;

use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentPayer;
use InvalidArgumentException;

/**
 * What a shipment is asked to be (courier-integration-design.md §6.1, §15.3 D1), as plain values: the caller reads the order and builds this;
 * this package never imports the Order package (rule 9).
 *
 * Amounts are integer minor units. `codMinor` null = prepaid. `declaredValueMinor` is the `invoiceValue` as sent (not an insurance value).
 * `options` and the snapshots hold NO personal data (no name, phone, e-mail, address): the order is their only source (§15.3).
 */
final class ShipmentSpec
{
    /**
     * @param  list<ShipmentParcelSpec>  $parcels  at least one
     * @param  array<string, mixed>  $options  size codes, open-before-payment, SMS: no personal data
     * @param  ?array<string, mixed>  $requestSnapshot  the redacted request, no contact fields, no token
     */
    public function __construct(
        public readonly DestinationKind $destinationKind,
        public readonly string $currency,
        public readonly array $parcels,
        public readonly ?string $destinationRef = null,
        public readonly ?string $originRef = null,
        public readonly ?string $serviceCode = null,
        public readonly ?int $codMinor = null,
        public readonly ?int $declaredValueMinor = null,
        public readonly ShipmentPayer $payer = ShipmentPayer::SENDER,
        public readonly array $options = [],
        public readonly ?array $requestSnapshot = null,
    ) {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException('A shipment currency is three capital letters.');
        }

        if ($parcels === [] || ! array_is_list($parcels)) {
            throw new InvalidArgumentException('A shipment has at least one parcel, in a list.');
        }

        foreach ($parcels as $parcel) {
            if (! $parcel instanceof ShipmentParcelSpec) {
                throw new InvalidArgumentException('Every parcel is a ShipmentParcelSpec.');
            }
        }

        foreach ([['cash on delivery', $codMinor], ['declared value', $declaredValueMinor]] as [$name, $amount]) {
            if ($amount !== null && $amount < 0) {
                throw new InvalidArgumentException("The {$name} amount cannot be negative.");
            }
        }

        foreach (['destinationRef' => $destinationRef, 'originRef' => $originRef, 'serviceCode' => $serviceCode] as $name => $value) {
            if ($value !== null && (trim($value) === '' || mb_strlen($value) > 64)) {
                throw new InvalidArgumentException("{$name} is 1 to 64 characters, or absent.");
            }
        }
    }
}
