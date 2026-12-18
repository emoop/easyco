<?php

namespace App\Services;

use App\Settings\StoreCountry;
use Illuminate\Support\Facades\DB;

/**
 * VAL-3: brings every STORED phone key to the one key (`PhoneKeys`: the E.164 form, or `u:` and nine digits for a value that cannot be read). Used by the migration
 * `rekey_phone_identity_keys` (so a deploy leaves no old key behind) and by `orders:rebuild-identity-keys` (the blocks part).
 *
 *  - orders: `phone_key` of every order that is not anonymised, from its own `phone` read in its own DELIVERY country (`country`);
 *  - order_blocks (type phone): `value_key` from the number staff blocked (`value_display`), read in the DELIVERY country of the order the block was made from
 *    (`source_order_id`); a block typed by hand has no country on record, so it is read in the store's country, as it always was.
 *
 * IDEMPOTENT: a row whose key is already the right one is not written, so a second run changes nothing. Chunks of 500 by id; counts only, never a number.
 */
final class PhoneKeyRebuild
{
    /** @return array{seen: int, changed: int} */
    public static function orders(): array
    {
        $counts = ['seen' => 0, 'changed' => 0];

        DB::table('orders')->whereNull('anonymised_at')->orderBy('id')->select(['id', 'phone', 'country', 'phone_key'])->chunkById(500, function ($rows) use (&$counts): void {
            foreach ($rows as $row) {
                $counts['seen']++;
                $key = PhoneKeys::for($row->phone === null ? null : (string) $row->phone, $row->country === null ? null : (string) $row->country);

                if ($key !== $row->phone_key) {
                    DB::table('orders')->where('id', $row->id)->update(['phone_key' => $key]);
                    $counts['changed']++;
                }
            }
        });

        return $counts;
    }

    /** @return array{seen: int, changed: int} */
    public static function blocks(): array
    {
        $counts = ['seen' => 0, 'changed' => 0];
        $storeCountry = app(StoreCountry::class)->currentOrNull();

        DB::table('order_blocks')->where('type', 'phone')->orderBy('id')->select(['id', 'value_key', 'value_display', 'source_order_id'])->chunkById(500, function ($rows) use (&$counts, $storeCountry): void {
            foreach ($rows as $row) {
                $counts['seen']++;
                $country = $row->source_order_id === null ? null : DB::table('orders')->where('id', $row->source_order_id)->value('country');
                $country = is_string($country) && $country !== '' ? $country : $storeCountry;
                $key = PhoneKeys::for($row->value_display === null ? null : (string) $row->value_display, $country);

                // a block whose number can no longer be keyed keeps what it has: it was blocked once and staff decide what to do with it
                if ($key !== null && $key !== $row->value_key) {
                    DB::table('order_blocks')->where('id', $row->id)->update(['value_key' => $key]);
                    $counts['changed']++;
                }
            }
        });

        return $counts;
    }
}
