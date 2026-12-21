<?php

use EasyCo\Values\PromotionCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * VAL-4c: a promo code is stored in ONE normal form, EasyCo\Values\PromotionCode (trimmed, MULTIBYTE lower-cased). Until now only ASCII was lower-cased, so a code typed with Cyrillic capitals («Лято10») was stored as typed and
 * a customer's «ЛЯТО10» found it only where the database collation happened to ignore case (MySQL, not SQLite). This brings the codes saved before to the normal form.
 *
 * Idempotent (a code already in the normal form is left alone; a second run changes nothing). Refuses — and changes NOTHING — if two codes would become one: it reports the NUMBER of such groups only (never a code),
 * and the merchant decides which of them to keep. Orders keep the code text they were placed with: an order, a sale line and a stored discount are never touched (VAL-4c, decision 5); only `promotions.code` moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        $changes = [];
        $seen = [];
        $collisions = 0;

        foreach (DB::table('promotions')->orderBy('id')->get(['id', 'code']) as $row) {
            $normal = PromotionCode::normalise((string) $row->code);

            if (isset($seen[$normal])) {
                $collisions++;
            }

            $seen[$normal] = true;

            if ($normal !== $row->code) {
                $changes[(int) $row->id] = $normal;
            }
        }

        if ($collisions > 0) {
            throw new RuntimeException("Promo codes not normalised: {$collisions} code(s) would become the same code as another one (they differ only in letter case). Nothing was changed. Rename or delete the duplicates, then run the migration again.");
        }

        DB::transaction(function () use ($changes): void {
            foreach ($changes as $id => $code) {
                DB::table('promotions')->where('id', $id)->update(['code' => $code]);
            }
        });
    }

    public function down(): void
    {
        // not reversible: the original capitals are not kept, and the normal form is the one every lookup uses
    }
};
