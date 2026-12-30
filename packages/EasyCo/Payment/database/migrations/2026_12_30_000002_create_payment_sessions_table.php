<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PAY-3 (payment-domain-design.md §9): one row per hosted payment page opened at a provider for a payment. No personal data.
     *
     *  - public_id: our ULID, the id the provider is given and sends back.
     *  - live_payment_id: STORED generated, the payment's id while the session is creating or open, else NULL; its unique index allows
     *    ONE live session per payment (the technique of payments.settled_order_id).
     *  - order_id is a plain string, like payments.order_id: the order belongs to another package.
     *  - paid_*, provider_payment_reference and unmatched_reason describe the money that really came in. A paid session with an
     *    unmatched_reason did NOT settle its payment.
     *
     * CHECKs: MySQL/MariaDB only (the supportsCheck() pattern). Prefix pse_, names explicit and short (CLAUDE.md rule 5).
     */
    public function up(): void
    {
        Schema::create('payment_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26);
            $table->unsignedBigInteger('payment_id');
            $table->string('order_id');
            $table->string('method');
            $table->string('mode', 8);
            $table->bigInteger('amount_minor');
            $table->char('amount_currency', 3);
            $table->string('provider_session_reference')->nullable();
            $table->string('status', 16);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('paid_at')->nullable();
            $table->string('provider_payment_reference')->nullable();
            $table->bigInteger('paid_amount_minor')->nullable();
            $table->char('paid_amount_currency', 3)->nullable();
            $table->string('unmatched_reason', 32)->nullable();

            $table->unique('public_id', 'pse_public_id_unique');
            $table->unique(['method', 'provider_session_reference'], 'pse_session_reference_unique');
            $table->unique(['method', 'provider_payment_reference'], 'pse_payment_reference_unique');
            $table->index('payment_id', 'pse_payment_idx');
            $table->index('order_id', 'pse_order_idx');
            $table->index(['status', 'expires_at'], 'pse_status_expires_idx');

            $table->foreign('payment_id', 'pse_payment_fk')->references('id')->on('payments')->restrictOnDelete();
        });

        Schema::table('payment_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('live_payment_id')->nullable()
                ->storedAs("CASE WHEN status IN ('creating','open') THEN payment_id ELSE NULL END");
            $table->unique('live_payment_id', 'pse_live_payment_unique');
        });

        if ($this->supportsCheck()) {
            foreach ([
                'pse_status_check' => "status COLLATE utf8mb4_bin IN ('creating','open','expired','paid')",
                'pse_mode_check' => "mode COLLATE utf8mb4_bin IN ('test','live')",
                'pse_amount_check' => 'amount_minor > 0 AND (paid_amount_minor IS NULL OR paid_amount_minor > 0)',
                'pse_open_check' => "status <> 'open' OR (provider_session_reference IS NOT NULL AND expires_at IS NOT NULL)",
                'pse_paid_check' => "(status = 'paid' AND paid_at IS NOT NULL AND provider_session_reference IS NOT NULL AND provider_payment_reference IS NOT NULL AND paid_amount_minor IS NOT NULL AND paid_amount_currency IS NOT NULL)"
                    ." OR (status <> 'paid' AND paid_at IS NULL AND provider_payment_reference IS NULL AND paid_amount_minor IS NULL AND paid_amount_currency IS NULL AND unmatched_reason IS NULL)",
                'pse_unmatched_check' => "unmatched_reason IS NULL OR unmatched_reason COLLATE utf8mb4_bin IN ('order_closed','already_paid','payment_not_open','amount_mismatch')",
            ] as $name => $rule) {
                DB::statement("ALTER TABLE payment_sessions ADD CONSTRAINT {$name} CHECK ({$rule})");
            }
        }
    }

    /** Refuses while any session exists: the table is the record of money that came in through a provider. */
    public function down(): void
    {
        if (Schema::hasTable('payment_sessions') && DB::table('payment_sessions')->exists()) {
            throw new RuntimeException('payment_sessions holds sessions; rolling back would destroy the record of money received. Nothing was changed.');
        }

        Schema::dropIfExists('payment_sessions');
    }

    private function supportsCheck(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
