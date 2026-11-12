<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * recipients_review_reason: set when something outside the schedule changed
 * who its reports ought to go to — the site moved to another client, the
 * client's contact addresses changed, or WordPress shows a different list
 * and the two edits can't be put in order. The schedule's recipients are a
 * copy taken when it was created, so none of those update them.
 *
 * While it is set, the schedule's unsent reports are held for review and
 * nothing from it sends by itself. An operator clears it by checking the
 * recipients and saving the schedule.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('client_report_schedules', 'recipients_review_reason')) {
            return;
        }

        Schema::table('client_report_schedules', function (Blueprint $table) {
            $table->string('recipients_review_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_report_schedules', function (Blueprint $table) {
            $table->dropColumn('recipients_review_reason');
        });
    }
};
