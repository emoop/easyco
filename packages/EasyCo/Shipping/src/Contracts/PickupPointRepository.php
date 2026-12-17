<?php

namespace EasyCo\Shipping\Contracts;

use DateTimeImmutable;
use EasyCo\Shipping\Carrier\PickupPoint;

/**
 * The local copy of a courier's points (courier-integration-design.md §3.1, §3.4). Written ONLY by the sync; the checkout
 * reads it (COUR-2a). A point is never deleted: one that is no longer listed is deactivated (CLAUDE.md rule 4).
 *
 * "Seen in this run" is the run's start instant: every row a run touches is stamped with it, and deactivateUnseen() takes
 * the active rows stamped EARLIER. The instant must therefore be strictly later than the previous run's.
 */
interface PickupPointRepository
{
    /**
     * VAL-2c: the widths of the `shipping_pickup_points` columns a point is written to, in characters. THE one place the sync reads them from (a test compares
     * them with the real columns, so a migration that widens one cannot leave this behind).
     */
    public const MAX_REFERENCE = 64;       // external_ref

    public const MAX_EXTERNAL_ID = 64;     // external_id

    public const MAX_COURIER_TYPE = 16;    // courier_type

    public const MAX_NAME = 255;           // name

    public const MAX_SETTLEMENT = 120;     // settlement_name

    public const MAX_POSTCODE = 12;        // postcode

    public const MAX_ADDRESS = 255;        // address_line

    /** How many points of the carrier are active right now (the circuit breaker's base). */
    public function activeCount(string $carrierCode): int;

    /**
     * Upserts a chunk of points by (carrier, reference) in ONE short transaction, stamps them with $runStartedAt,
     * reactivates a point that is listed again, and keeps its first-seen time.
     *
     * @param  list<PickupPoint>  $points
     * @return array{new: int, changed: int, unchanged: int}
     */
    public function upsertChunk(string $carrierCode, array $points, DateTimeImmutable $runStartedAt): array;

    /** Deactivates the carrier's active points not stamped by the run that started at $runStartedAt; returns how many. */
    public function deactivateUnseen(string $carrierCode, DateTimeImmutable $runStartedAt): int;
}
