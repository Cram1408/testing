<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments/checkout hardening (BUG-033/041/043/058/061).
 * Additive and nullable/defaulted only: existing orders are untouched.
 *  - expires_at: when an unpaid/still-pending order auto-cancels and
 *    releases its stock reservation.
 *  - stock_released_at: one-time restock flag so cancel/expiry/admin
 *    restock can never double-restock (BUG-043).
 *  - idempotency_key_hash: sha256 of the checkout idempotency token,
 *    unique so a double-submit/replay creates exactly one order.
 *  - packaging_fee: the packaging charge actually charged (was a
 *    setting that was never applied or shown, BUG-061).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->index();
            }
            if (! Schema::hasColumn('orders', 'stock_released_at')) {
                $table->timestamp('stock_released_at')->nullable();
            }
            if (! Schema::hasColumn('orders', 'idempotency_key_hash')) {
                $table->string('idempotency_key_hash', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('orders', 'packaging_fee')) {
                $table->decimal('packaging_fee', 10, 2)->default(0);
            }
        });
    }

    public function down(): void
    {
        // Drop indexes before columns (SQLite cannot drop an indexed
        // column in one step; same hazard as the gateway-fields fix).
        foreach (['orders_expires_at_index', 'orders_idempotency_key_hash_unique'] as $index) {
            try {
                Schema::table('orders', fn (Blueprint $table) => $table->dropIndex($index));
            } catch (\Throwable) {
                // Index may not exist on a partially-migrated database.
            }
        }

        Schema::table('orders', function (Blueprint $table) {
            foreach (['expires_at', 'stock_released_at', 'idempotency_key_hash', 'packaging_fee'] as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
