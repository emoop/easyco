<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `shipment_parcels` (courier-integration-design.md §6.1): the parcels of one shipment. The foreign key to `shipments` is the aggregate's OWN
 * (inside the package) and cascades; shipments are never deleted in practice (rule 4), the cascade only keeps a test's cleanup honest.
 *
 * `size_code` is BOX NOW's 1 / 2 / 3 (§15.3); no CHECK, because another courier may use another scale. Unique `shpp_seq_uq (shipment_id, seq)`.
 *
 * IDENTIFIER LENGTHS (rule 5): shpp_seq_uq, shpp_shipment_fk, shpp_weight_check. Idempotent (rule 6).
 */
return new class extends Migration
{
    private const TABLE = 'shipment_parcels';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->id();
                $table->char('shipment_id', 26);
                $table->unsignedSmallInteger('seq');
                $table->string('external_parcel_id', 64)->nullable();
                $table->string('tracking_number', 64)->nullable();
                $table->unsignedSmallInteger('size_code')->nullable();
                $table->integer('weight_grams');
                $table->string('carrier_status', 20)->nullable();
                $table->timestamp('last_event_at')->nullable();

                $table->unique(['shipment_id', 'seq'], 'shpp_seq_uq');
                $table->foreign('shipment_id', 'shpp_shipment_fk')->references('id')->on('shipments')->cascadeOnDelete();
            });
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! $this->hasCheck()) {
            DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT shpp_weight_check CHECK (weight_grams >= 0)');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->exists()) {
            throw new RuntimeException('shipment_parcels holds parcels; rolling back would destroy the record of waybills. Nothing was changed.');
        }

        Schema::dropIfExists(self::TABLE);
    }

    private function hasCheck(): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', self::TABLE)
            ->where('CONSTRAINT_NAME', 'shpp_weight_check')
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
