<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * companion_tls_verify: whether Control validates this site's TLS
 * certificate on Companion/Renegade calls. On for every site by default.
 * It exists so one origin with an incomplete certificate chain can be
 * exempted without switching verification off for the whole fleet, which
 * is what the single global flag used to force.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sites', 'companion_tls_verify')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            // INSTANT add at end of table (sites is hit continuously by the
            // uptime probe and the dashboard).
            DB::statement('SET SESSION lock_wait_timeout = 15');
            DB::statement('ALTER TABLE sites ADD COLUMN companion_tls_verify TINYINT(1) NOT NULL DEFAULT 1, ALGORITHM=INSTANT');

            return;
        }

        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('companion_tls_verify')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('companion_tls_verify');
        });
    }
};
