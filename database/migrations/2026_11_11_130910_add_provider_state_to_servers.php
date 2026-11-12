<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * servers.provider_state: the last non-running state the cloud provider
 * reported for this server's instance (off, suspended, locked), or null
 * while it runs normally. clockwork:poll-servers sets it and alerts once on
 * each change, so a powered-off or billing-suspended instance is reported
 * instead of silently turning `unknown`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('servers', 'provider_state')) {
            return;
        }

        Schema::table('servers', function (Blueprint $table) {
            $table->string('provider_state', 16)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('servers', 'provider_state')) {
            Schema::table('servers', function (Blueprint $table) {
                $table->dropColumn('provider_state');
            });
        }
    }
};
