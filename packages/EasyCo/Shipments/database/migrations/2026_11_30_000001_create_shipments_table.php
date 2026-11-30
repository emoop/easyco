<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `shipments` (courier-integration-design.md §6.1 as changed by §15.3 D1): one row per courier waybill ATTEMPT for an order.
 * NEVER DELETED (rule 4): a cancelled or failed shipment stays as history and a new attempt is a new row.
 *
 * `order_id` has NO foreign key: it names another package's table (rule 9), the app layer guards its existence. `created_by` / `cancelled_by`
 * are staff ids, likewise without a key.
 *
 * DATABASE GUARDS (rule 2):
 *   - unique `shp_order_attempt_uq (order_id, attempt)`;
 *   - `live_key`: a STORED GENERATED column, `order_id` while the state is requesting / created / unknown / cancel_requested, else NULL, with the
 *     unique index `shp_one_live_uq`: a second LIVE shipment for one order is impossible even if the lock and the app check are bypassed
 *     (several NULLs are allowed in a unique index). MySQL / MariaDB and SQLite (3.31+) both support it;
 *   - unique `shp_carrier_ext_uq (carrier_code, external_id)`: a courier's id appears once (NULLs allowed);
 *   - CHECKs (MySQL / MariaDB only, the supportsCheck() pattern; compared in a BINARY collation, because the columns' own collation is
 *     case-insensitive and a plain IN would let 'CREATED' through): state, destination kind and payer are from their closed lists, the three
 *     amounts and the weight are >= 0, the attempt is >= 1.
 *
 * IDENTIFIER LENGTHS (rule 5, all under 64): shp_order_attempt_uq, shp_one_live_uq, shp_carrier_ext_uq, shp_open_idx, shp_state_check,
 * shp_kind_check, shp_payer_check, shp_attempt_check, shp_cod_check, shp_declared_check, shp_weight_check.
 *
 * Idempotent (rule 6): MySQL DDL is not transactional; a table or a CHECK that is already there is left alone.
 */
return new class extends Migration
{
    private const TABLE = 'shipments';

    private const LIVE_KEY = "CASE WHEN state IN ('requesting','created','unknown','cancel_requested') THEN order_id END";

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->char('id', 26)->primary();
                $table->string('order_id', 40);
                $table->string('carrier_code', 32);
                $table->unsignedSmallInteger('attempt');
                $table->string('reference', 64);
                $table->string('state', 20);
                $table->string('carrier_status', 20)->nullable();
                $table->string('external_id', 64)->nullable();
                $table->string('tracking_number', 64)->nullable();
                $table->string('service_code', 64)->nullable();
                $table->string('destination_kind', 10);
                $table->string('destination_ref', 64)->nullable();
                $table->string('origin_ref', 64)->nullable();
                $table->bigInteger('cod_minor')->nullable();
                $table->char('currency', 3);
                $table->bigInteger('declared_value_minor')->nullable();
                $table->integer('weight_grams');
                $table->unsignedSmallInteger('parcel_count');
                $table->string('payer', 12);
                $table->json('options')->nullable();
                $table->string('label_path', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->json('request_snapshot')->nullable();
                $table->json('response_snapshot')->nullable();
                $table->string('error_code', 64)->nullable();
                $table->timestamp('error_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();

                $table->string('live_key', 40)->nullable()->storedAs(self::LIVE_KEY);

                $table->unique(['order_id', 'attempt'], 'shp_order_attempt_uq');
                $table->unique('live_key', 'shp_one_live_uq');
                $table->unique(['carrier_code', 'external_id'], 'shp_carrier_ext_uq');
                $table->index(['carrier_code', 'state', 'carrier_status'], 'shp_open_idx');
            });
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->addCheck('shp_state_check', "state COLLATE utf8mb4_bin IN ('requesting','created','cancel_requested','cancelled','failed','unknown')");
            $this->addCheck('shp_kind_check', "destination_kind COLLATE utf8mb4_bin IN ('address','office','locker')");
            $this->addCheck('shp_payer_check', "payer COLLATE utf8mb4_bin IN ('sender','recipient','third_party')");
            $this->addCheck('shp_attempt_check', 'attempt >= 1');
            $this->addCheck('shp_cod_check', 'cod_minor >= 0');
            $this->addCheck('shp_declared_check', 'declared_value_minor >= 0');
            $this->addCheck('shp_weight_check', 'weight_grams >= 0');
        }
    }

    /** Refuses while any shipment exists: the table is the record of waybills (rule 4). */
    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->exists()) {
            throw new RuntimeException('shipments holds shipments; rolling back would destroy the record of waybills. Nothing was changed.');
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
