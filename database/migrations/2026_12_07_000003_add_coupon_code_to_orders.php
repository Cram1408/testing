<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// BUG-015: record which coupon produced discount_amount.
// BUG-064: idempotent up/down (guarded by column existence).
return new class extends Migration {
    public function up(): void {
        if (! Schema::hasColumn('orders', 'coupon_code')) {
            Schema::table('orders', fn (Blueprint $table) => $table->string('coupon_code', 20)->nullable()->after('discount_amount'));
        }
    }
    public function down(): void {
        if (Schema::hasColumn('orders', 'coupon_code')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('coupon_code'));
        }
    }
};
