<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `shipment_events` (courier-integration-design.md §6.1 as changed by §15.3 D1, §15.13.3 R3): the shipment's APPEND-ONLY history. No updated_at,
 * no delete path. The hook `eventKey` is `shpe:<id>` of the row written in the same transaction as the state change.
 *
 * `source`: `staff` and `system` in COUR-3a; `webhook` and `poll` are accepted already (room for COUR-3b). `transition` is one of the eight names
 * (created, failed, unknown, resolved_created, resolved_not_created, cancel_requested, cancelled, label_stored). `carrier_event` and
 * `mapped_status` are for COUR-3b and stay NULL until then. `cod_collected_minor` is the door for the cash-on-delivery reconciliation (R4b).
 * `detail` holds NO personal data. `staff_id` is a staff id without a foreign key (another package's table, rule 9).
 *
 * `dedupe_key` = `<shipment id>:<transition>:<n-th occurrence of the transition>`, unique `shpe_dedupe_uq`: the same fact written twice is refused
 * by the database. `shipment_id` is a RESTRICTING foreign key (history is never cascaded away, rule 4); `parcel_id` is nullable.
 *
 * IDENTIFIER LENGTHS (rule 5): shpe_dedupe_uq, shpe_shipment_idx, shpe_shipment_fk, shpe_parcel_fk, shpe_source_check, shpe_transition_check,
 * shpe_cod_check. CHECKs MySQL / MariaDB only, in a BINARY collation. Idempotent (rule 6).
 */
return new class extends Migration
{
    private const TABLE = 'shipment_events';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->id();
                $table->char('shipment_id', 26);
                $table->unsignedBigInteger('parcel_id')->nullable();
                $table->string('source', 10);
                $table->string('transition', 24);
                $table->string('carrier_event', 64)->nullable();
                $table->string('mapped_status', 20)->nullable();
                $table->timestamp('occurred_at', 6);
                $table->timestamp('received_at', 6)->nullable();
                $table->string('dedupe_key', 128);
                $table->bigInteger('cod_collected_minor')->nullable();
                $table->string('detail', 255)->nullable();
                $table->unsignedBigInteger('staff_id')->nullable();

                $table->unique('dedupe_key', 'shpe_dedupe_uq');
                $table->index(['shipment_id', 'id'], 'shpe_shipment_idx');
                $table->foreign('shipment_id', 'shpe_shipment_fk')->references('id')->on('shipments')->restrictOnDelete();
                $table->foreign('parcel_id', 'shpe_parcel_fk')->references('id')->on('shipment_parcels')->restrictOnDelete();
            });
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->addCheck('shpe_source_check', "source COLLATE utf8mb4_bin IN ('staff','system','webhook','poll')");
            $this->addCheck('shpe_transition_check', "transition COLLATE utf8mb4_bin IN ('created','failed','unknown','resolved_created','resolved_not_created','cancel_requested','cancelled','label_stored')");
            $this->addCheck('shpe_cod_check', 'cod_collected_minor >= 0');
        }
    }

    /** Refuses while any row exists: the table is the shipments' history. */
    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->exists()) {
            throw new RuntimeException('shipment_events holds history; rolling back would destroy it. Nothing was changed.');
        }

        Schema::dropIfExists(self::TABLE);
    }

    private function addCheck(string $name, string $expression): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', self::TABLE)
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
        }
    }
};
