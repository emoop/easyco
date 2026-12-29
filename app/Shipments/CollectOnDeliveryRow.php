<?php

namespace App\Shipments;

/**
 * One row behind the amount to collect on delivery. The currency is the order's.
 *
 * - `name`: the line's stored product name; null for the delivery row (the courier's module words it).
 * - `totalMinor`: the WHOLE row (all `quantity` units), tax included, after every discount. It may be 0.
 */
final readonly class CollectOnDeliveryRow
{
    public function __construct(
        public CollectOnDeliveryRowKind $kind,
        public ?string $name,
        public int $quantity,
        public int $totalMinor,
    ) {}
}
