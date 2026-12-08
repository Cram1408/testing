<?php

use App\Support\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * BUG-045: per-user JWT token version for mass revocation.
     * BUG-051: normalise legacy phone formats ("+91 98765 43210") to the
     * canonical 10-digit form so they cannot duplicate a 10-digit number.
     * Rows whose normalised phone would collide with another account are
     * left untouched for manual resolution (see fix report).
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'token_version')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedInteger('token_version')->default(0);
            });
        }

        $taken = DB::table('users')->whereNotNull('phone')->pluck('phone', 'id')->all();
        foreach (DB::table('users')->whereNotNull('phone')->get(['id', 'phone']) as $row) {
            $normalized = PhoneNumber::normalize($row->phone);
            if ($normalized === null || $normalized === $row->phone || ! PhoneNumber::isValid($normalized)) {
                continue;
            }
            $collision = collect($taken)->except($row->id)->contains($normalized);
            if ($collision) {
                continue;
            }
            DB::table('users')->where('id', $row->id)->update(['phone' => $normalized]);
            $taken[$row->id] = $normalized;
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'token_version')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('token_version');
            });
        }
        // Phone normalisation is not reversed (original formats are lost).
    }
};
