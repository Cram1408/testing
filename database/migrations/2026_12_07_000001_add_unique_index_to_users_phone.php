<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// BUG-018: phone is nullable (multiple NULLs allowed); NOTE: this migration
// will fail on a real DB that already contains duplicate non-null phones —
// deduplicate those accounts before deploying.
return new class extends Migration {
    public function up(): void {
        Schema::table('users', fn (Blueprint $table) => $table->unique('phone'));
    }
    public function down(): void {
        Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['phone']));
    }
};
