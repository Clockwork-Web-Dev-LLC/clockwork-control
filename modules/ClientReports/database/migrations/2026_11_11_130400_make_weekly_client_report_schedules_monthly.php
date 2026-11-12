<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Weekly report schedules become monthly. Every run reports on the previous
 * calendar month, so a weekly schedule only recompiled the same month each
 * week; the client never got a weekly report. A weekly schedule's next run
 * (some day next week) moves to the 1st of next month, when the next new
 * period is ready; one already due is left due.
 *
 * Done with the query builder, so it doesn't count as a recipient-settings
 * edit (recipients_changed_at) in the WordPress sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        $nextFirst = Carbon::now()->addMonthNoOverflow()->startOfMonth();

        DB::table('client_report_schedules')
            ->where('frequency', 'weekly')
            ->where('next_run_at', '>', Carbon::now())
            ->update(['next_run_at' => $nextFirst]);

        DB::table('client_report_schedules')
            ->where('frequency', 'weekly')
            ->update(['frequency' => 'monthly']);
    }

    public function down(): void
    {
        // Which schedules were weekly isn't kept; they stay monthly.
    }
};
