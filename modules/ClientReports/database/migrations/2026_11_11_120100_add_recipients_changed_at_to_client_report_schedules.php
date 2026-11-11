<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * recipients_changed_at: when the schedule's recipients, frequency or
 * enabled state last really changed — on either side.
 *
 * The WordPress ↔ Control recipient sync decides which side is newer by
 * comparing WordPress's edit time with Control's. It used updated_at for
 * Control's, but updated_at also moves every time a report run advances
 * next_run_at or records last_sent_at. A monthly run was therefore enough
 * to make Control look newer than a client's edit made the day before, and
 * the next sync pushed the old recipients back over it.
 *
 * Existing rows start from their current updated_at: nothing better is
 * known about them, and from here on only real edits move the value.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('client_report_schedules', 'recipients_changed_at')) {
            Schema::table('client_report_schedules', function (Blueprint $table) {
                $table->timestamp('recipients_changed_at')->nullable()->after('is_enabled');
            });
        }

        DB::table('client_report_schedules')
            ->whereNull('recipients_changed_at')
            ->update(['recipients_changed_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('client_report_schedules', function (Blueprint $table) {
            $table->dropColumn('recipients_changed_at');
        });
    }
};
