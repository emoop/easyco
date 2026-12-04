<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * COUR-2c stage 4a (order-delivery-edit-design.md §B «Override»): whether the stored delivery price was typed by staff. Only
     * App\Services\DeliveryChange\OrderDeliveryChanger writes it; it says nothing about the money, which is `shipping_minor`.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('shipping_price_is_manual')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('shipping_price_is_manual');
        });
    }
};
