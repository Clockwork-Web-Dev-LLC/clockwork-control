<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The SSH host key each server is trusted to present. Empty on every
 * existing row: the next successful connection records it (trust on first
 * use), and from then on SshClient refuses to log in to a server presenting
 * a different key until an admin accepts it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('servers', 'ssh_host_key_fingerprint')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('SET SESSION lock_wait_timeout = 15');
            DB::statement(
                'ALTER TABLE servers'
                .' ADD COLUMN ssh_host_key_fingerprint VARCHAR(80) NULL,'
                .' ADD COLUMN ssh_host_key_type VARCHAR(64) NULL,'
                .' ADD COLUMN ssh_host_key_pinned_at TIMESTAMP NULL,'
                .' ALGORITHM=INSTANT'
            );

            return;
        }

        Schema::table('servers', function (Blueprint $table) {
            $table->string('ssh_host_key_fingerprint', 80)->nullable();
            $table->string('ssh_host_key_type', 64)->nullable();
            $table->timestamp('ssh_host_key_pinned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['ssh_host_key_fingerprint', 'ssh_host_key_type', 'ssh_host_key_pinned_at']);
        });
    }
};
