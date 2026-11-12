<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * login_protection_lost_at: when clockwork:detect-login-protection-loss
 * first found the site meant to run Gatekeeper but with no login limiter
 * at all (see Site::withLostLoginProtection()). Null while protected. It
 * lets the daily check alert once on the way in and once on recovery
 * instead of every day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sites', 'login_protection_lost_at')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            // INSTANT add at end of table (sites is hit continuously by the
            // uptime probe and the dashboard).
            DB::statement('SET SESSION lock_wait_timeout = 15');
            DB::statement('ALTER TABLE sites ADD COLUMN login_protection_lost_at TIMESTAMP NULL DEFAULT NULL, ALGORITHM=INSTANT');

            return;
        }

        Schema::table('sites', function (Blueprint $table) {
            $table->timestamp('login_protection_lost_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('sites', 'login_protection_lost_at')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->dropColumn('login_protection_lost_at');
            });
        }
    }
};
