<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BUG-011: bind Razorpay verification to the local order.
 * Additive only: all columns nullable, existing rows untouched.
 * gateway_amount is stored in paise (the unit Razorpay uses).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'gateway_order_id')) {
                $table->string('gateway_order_id')->nullable()->index();
            }
            if (! Schema::hasColumn('orders', 'gateway_payment_id')) {
                // Unique so one gateway payment can never settle two orders.
                $table->string('gateway_payment_id')->nullable()->unique();
            }
            if (! Schema::hasColumn('orders', 'gateway_amount')) {
                $table->unsignedBigInteger('gateway_amount')->nullable();
            }
            if (! Schema::hasColumn('orders', 'gateway_currency')) {
                $table->string('gateway_currency', 3)->nullable();
            }
        });
    }

    public function down(): void
    {
        // BUG-064: drop indexes first — SQLite cannot drop an indexed column.
        $indexes = Schema::getIndexListing('orders');
        Schema::table('orders', function (Blueprint $table) use ($indexes) {
            if (in_array('orders_gateway_payment_id_unique', $indexes, true)) {
                $table->dropUnique(['gateway_payment_id']);
            }
            if (in_array('orders_gateway_order_id_index', $indexes, true)) {
                $table->dropIndex(['gateway_order_id']);
            }
        });
        Schema::table('orders', function (Blueprint $table) {
            foreach (['gateway_order_id', 'gateway_payment_id', 'gateway_amount', 'gateway_currency'] as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
