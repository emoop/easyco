<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEC-4a (owner decision 2): a guest order placed with the email of a VERIFIED account is no longer attached on its own. One row here per such
 * order: the account whose owner was asked «is this yours?» (one mail, a signed link valid until `expires_at`), and `confirmed_at` once the
 * owner, logged in to THAT account, confirmed. While a row is open the order stays a guest order and GuestOrderAttacher's bulk attach
 * (verification, email change, the command) leaves it alone; an expired row stays as the record that the owner was asked and did not answer.
 *
 * One row per order (unique): a placement asks once. App-layer table (it links two domains: Order and Account), so it lives in the app's
 * migrations, with explicit short index names (CLAUDE.md rule 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_attach_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'oar_order_fk')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts', 'id', 'oar_account_fk')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique('order_id', 'oar_order_unique');
            $table->index(['account_id', 'confirmed_at'], 'oar_account_confirmed_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_attach_requests');
    }
};
