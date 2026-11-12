<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * sha256 / sha256_recorded_at: the content hash of an allowlisted file at
 * the time it was allowlisted (or, for rows that predate this column, at
 * the first scan afterwards). An allowlist entry only covers that exact
 * content, so a later change to an allowlisted core file — a backdoor added
 * to a file allowlisted for a host patch — is reported again. Small table,
 * plain ALTER.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('site_core_checksum_allowlist', 'sha256')) {
            return;
        }

        Schema::table('site_core_checksum_allowlist', function (Blueprint $table) {
            $table->string('sha256', 64)->nullable();
            $table->timestamp('sha256_recorded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_core_checksum_allowlist', function (Blueprint $table) {
            $table->dropColumn(['sha256', 'sha256_recorded_at']);
        });
    }
};
