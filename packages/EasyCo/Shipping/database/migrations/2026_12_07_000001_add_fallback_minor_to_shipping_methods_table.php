<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MOD-4 / X5 (paid-modules-design.md §1.2): the FALLBACK price of a CARRIER method, in minor units: the amount shown when the carrier gives no answer in
     * time, so the customer is never left without a price. Nullable: no fallback (every existing method, and every method of another kind) = today's behaviour.
     * The entity (ShippingMethod::setFallbackMinor) allows it only on a CARRIER method and never below 0. A plain nullable column: no CHECK, no index.
     *
     * IDEMPOTENT (rule 6): a column that is already there is left alone, in up() and in down().
     */
    public function up(): void
    {
        if (! Schema::hasColumn('shipping_methods', 'fallback_minor')) {
            Schema::table('shipping_methods', function (Blueprint $table) {
                $table->bigInteger('fallback_minor')->nullable()->after('free_above_minor');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('shipping_methods', 'fallback_minor')) {
            Schema::table('shipping_methods', function (Blueprint $table) {
                $table->dropColumn('fallback_minor');
            });
        }
    }
};
