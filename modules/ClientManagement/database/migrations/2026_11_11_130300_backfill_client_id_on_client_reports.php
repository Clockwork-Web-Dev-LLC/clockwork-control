<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * client_reports.client_id was never written, so every client's report
 * history and count were empty. Reports are now stamped with the site's
 * client when they are created; existing ones get the site's current
 * client, the best that is known about them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('client_reports', 'client_id') || ! Schema::hasColumn('sites', 'client_id')) {
            return;
        }

        DB::table('client_reports')
            ->whereNull('client_id')
            ->update(['client_id' => DB::raw('(SELECT sites.client_id FROM sites WHERE sites.id = client_reports.site_id)')]);
    }

    public function down(): void
    {
        // Leaves the values: they are correct, and the column predates this.
    }
};
