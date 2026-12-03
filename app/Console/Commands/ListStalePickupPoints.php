<?php

namespace App\Console\Commands;

use App\Couriers\PickupPointMatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan orders:stale-pickup-points` (COUR-2c stage 1). READ ONLY: it lists the orders that have an `order_pickup_points` row which no longer
 * matches their delivery (App\Couriers\PickupPointMatch), left by an edit made before the editor started removing such rows. It changes nothing.
 * The output holds order ids and a count only. An anonymised order is not listed: its references are blanked on purpose.
 */
class ListStalePickupPoints extends Command
{
    protected $signature = 'orders:stale-pickup-points';

    protected $description = 'List the ids of orders whose pick-up point row no longer matches their delivery. Read only.';

    public function handle(): int
    {
        $rows = DB::table('order_pickup_points as p')
            ->join('orders as o', 'o.id', '=', 'p.order_id')
            ->whereNull('o.anonymised_at')
            ->orderBy('o.id')
            ->select('o.id', 'o.delivery_type', 'o.carrier_code', 'o.pickup_point_reference', 'p.carrier_code as point_carrier_code', 'p.external_ref')
            ->get();

        $stale = $rows->reject(static fn (object $row): bool => PickupPointMatch::matches(
            $row->delivery_type, $row->carrier_code, $row->pickup_point_reference, $row->point_carrier_code, $row->external_ref,
        ));

        $this->line(sprintf('Orders with a pick-up point row that no longer matches: %d (read only, nothing was changed).', $stale->count()));

        foreach ($stale as $row) {
            $this->line('  order '.$row->id);
        }

        return self::SUCCESS;
    }
}
