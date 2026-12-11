<?php

use App\Couriers\CourierDirectory;
use App\Couriers\PickupPointChoice;
use EasyCo\Shipping\Enums\ShippingDeliveryType;
use EasyCo\Shipping\Enums\ShippingDestinationScope;
use EasyCo\Shipping\ShippingCode;
use EasyCo\Shipping\ShippingMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * COUR-fix-3 (findings log F-003): an ADDRESS shipping method carries its courier's canonical `carrier_code`, as the writer now stores it on every save
 * (ShippingMethodWriter::carrierCodeFor()). This back-fills the methods saved before: a NON-carrier method that serves no office and no locker, whose «Куриер»
 * name is an installed courier (CourierDirectory::canonicalCode(), any spelling), and whose `carrier_code` is still NULL.
 *
 * Idempotent: only NULL is ever written to, so a second run changes nothing and a value already there (a hand-patched row) is never overwritten.
 * A method without a courier, or with a courier that is not an installed one, stays NULL. Pick-up and CARRIER methods are not touched.
 *
 * down() is a no-op ON PURPOSE: after this runs, a row it filled cannot be told apart from one the admin saved later (the writer stores the same value),
 * so «put NULL back» would also strip codes it never wrote, and NULL is exactly the defect (an Econt address order without its courier).
 */
return new class extends Migration
{
    public function up(): void
    {
        $directory = app(CourierDirectory::class);

        $rows = DB::table('shipping_methods')
            ->whereNull('carrier_code')
            ->whereNotNull('courier')
            ->where('kind', '!=', 'carrier')
            ->get(['id', 'courier', 'delivery_type', 'destination_scope']);

        foreach ($rows as $row) {
            $served = ShippingMethod::servedKindsFor(
                $row->delivery_type === null ? null : ShippingDeliveryType::tryFrom((string) $row->delivery_type),
                ShippingDestinationScope::tryFrom((string) $row->destination_scope) ?? ShippingDestinationScope::ADDRESS,
            );

            if (PickupPointChoice::offersPoints($served)) {
                continue;
            }

            $code = $directory->canonicalCode((string) $row->courier);

            if ($code === null || ! ShippingCode::isValid($code) || $directory->descriptor($code) === null) {
                continue;
            }

            // NULL only, re-checked in the write itself: never overwrites a value set meanwhile
            DB::table('shipping_methods')->where('id', $row->id)->whereNull('carrier_code')->update(['carrier_code' => $code]);
        }
    }

    public function down(): void
    {
        // no-op: see the class docblock
    }
};
