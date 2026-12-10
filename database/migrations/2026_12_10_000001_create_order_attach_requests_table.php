<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEC-4a.1 (owner decision 2, reworked): a guest order placed with the email of a VERIFIED account is not attached on its own, and no mail is sent.
 * One row here per such order, written at placement: the account whose owner may claim it, and what the owner did:
 *
 *  - `pending`   the order is listed in the owner's account («Има N поръчки с вашия имейл, направени без вход.»);
 *  - `added`     the owner, logged in, pressed «Добави към профила»: the order is the account's (orders.account_id);
 *  - `dismissed` the owner pressed «Не е моя»: hidden from that account for good, the order stays a guest order.
 *
 * While a row exists GuestOrderAttacher's bulk attach (verification, email change, the command) leaves the order alone. No expiry, no signed link.
 * One row per order (unique). App-layer table (it links two domains: Order and Account), explicit short index names (CLAUDE.md rule 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_attach_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'oar_order_fk')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts', 'id', 'oar_account_fk')->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique('order_id', 'oar_order_unique');
            $table->index(['account_id', 'status'], 'oar_account_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_attach_requests');
    }
};
