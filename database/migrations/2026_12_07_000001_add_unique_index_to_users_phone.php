<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// BUG-018: phone is nullable (multiple NULLs allowed); NOTE: this migration
// will fail on a real DB that already contains duplicate non-null phones —
// deduplicate those accounts before deploying.
// BUG-064: idempotent up/down (guarded by index existence).
return new class extends Migration {
    public function up(): void {
        if (! in_array('users_phone_unique', Schema::getIndexListing('users'), true)) {
            Schema::table('users', fn (Blueprint $table) => $table->unique('phone'));
        }
    }
    public function down(): void {
        if (in_array('users_phone_unique', Schema::getIndexListing('users'), true)) {
            Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['phone']));
        }
    }
};
