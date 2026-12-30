<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PAY-3: when and in which mode a PROVIDER got the money of a payment. Written only by Payment::capture().
     *
     *  - UNIQUE (method, provider_reference): one provider payment settles one payment, in the whole shop. NULLs stay free.
     *  - CHECKs (MySQL/MariaDB only, the supportsCheck() pattern): `captured` exactly when captured_at is set; captured money has the
     *    provider's reference and its mode; it is never also confirmed by staff, and never voided.
     *
     * MySQL cannot roll back DDL, so every row is checked BEFORE the first ALTER. A row that breaks a rule stops the migration with
     * its id and nothing is changed. No row is repaired: only a person can say when the money of an old `captured` row came in.
     */
    public function up(): void
    {
        $this->refuseIf(
            DB::table('payments')->where('status', 'captured')->orderBy('id')->pluck('id')->all(),
            'are captured without the moment and the mode of the capture',
        );

        $duplicated = DB::table('payments')->whereNotNull('provider_reference')->groupBy('method', 'provider_reference')
            ->havingRaw('COUNT(*) > 1')->selectRaw('method, provider_reference');
        $this->refuseIf(
            DB::table('payments')->joinSub($duplicated, 'twice', static fn ($join) => $join
                ->on('twice.method', '=', 'payments.method')->on('twice.provider_reference', '=', 'payments.provider_reference'))
                ->orderBy('payments.id')->pluck('payments.id')->all(),
            'share one provider reference',
        );

        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('captured_at')->nullable()->after('settlement_reason');
            $table->string('provider_mode', 8)->nullable()->after('captured_at');
            $table->unique(['method', 'provider_reference'], 'pay_method_reference_unique');
        });

        if ($this->supportsCheck()) {
            DB::statement("ALTER TABLE payments ADD CONSTRAINT pay_captured_at_check CHECK ((status = 'captured') = (captured_at IS NOT NULL))");
            DB::statement("ALTER TABLE payments ADD CONSTRAINT pay_captured_provider_check CHECK ((captured_at IS NULL AND provider_mode IS NULL) OR (captured_at IS NOT NULL AND provider_reference IS NOT NULL AND provider_mode IS NOT NULL AND provider_mode COLLATE utf8mb4_bin IN ('test','live')))");
            DB::statement('ALTER TABLE payments ADD CONSTRAINT pay_captured_confirmed_check CHECK (captured_at IS NULL OR confirmed_at IS NULL)');
            DB::statement('ALTER TABLE payments ADD CONSTRAINT pay_captured_voided_check CHECK (captured_at IS NULL OR voided_at IS NULL)');
        }
    }

    /** Refuses while a payment is captured: dropping the columns would destroy when the money came in. */
    public function down(): void
    {
        $this->refuseIf(DB::table('payments')->whereNotNull('captured_at')->orderBy('id')->pluck('id')->all(), 'are captured; rolling back would destroy when the money came in');

        if ($this->supportsCheck()) {
            foreach (['pay_captured_voided_check', 'pay_captured_confirmed_check', 'pay_captured_provider_check', 'pay_captured_at_check'] as $check) {
                DB::statement("ALTER TABLE payments DROP CONSTRAINT {$check}");
            }
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('pay_method_reference_unique');
            $table->dropColumn(['provider_mode', 'captured_at']);
        });
    }

    /** @param list<int|string> $ids */
    private function refuseIf(array $ids, string $why): void
    {
        if ($ids !== []) {
            throw new RuntimeException(sprintf('payments.id %s%s %s. Nothing was changed.', implode(', ', array_slice($ids, 0, 20)), count($ids) > 20 ? ' and '.(count($ids) - 20).' more' : '', $why));
        }
    }

    private function supportsCheck(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
