<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // BUG-064: idempotent — safe to re-run after a partial failure.
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'google_id')) {
                $table->string('google_id')->nullable()->unique()->after('email');
            }
            if (! Schema::hasColumn('users', 'avatar')) {
                $table->string('avatar')->nullable()->after('google_id');
            }
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        // BUG-064: do NOT restore password NOT NULL — Google-only users
        // have a null password and the rollback would fail (or worse,
        // tempt deleting them). Password stays nullable; only the
        // Google columns are dropped, if present.
        // SQLite refuses to drop a column that still has a unique index.
        if (in_array('users_google_id_unique', Schema::getIndexListing('users'), true)) {
            Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['google_id']));
        }
        Schema::table('users', function (Blueprint $table) {
            foreach (['google_id', 'avatar'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
