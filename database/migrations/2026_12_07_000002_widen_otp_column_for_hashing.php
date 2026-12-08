<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// BUG-020: OTPs are now stored hashed (bcrypt), needing more than 6 chars.
// Existing plaintext rows become unverifiable — they expire within 10 minutes.
return new class extends Migration {
    public function up(): void {
        Schema::table('otp_verifications', fn (Blueprint $table) => $table->string('otp', 255)->change());
    }
    public function down(): void {
        Schema::table('otp_verifications', fn (Blueprint $table) => $table->string('otp', 6)->change());
    }
};
