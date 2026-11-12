<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * servers.gridpane_server_id: GridPane's id for a server, kept apart from
 * provider/provider_id, which describe the cloud instance (DigitalOcean,
 * Vultr, ...) used for metrics and deletion checks.
 *
 * The GridPane import used to store its id in provider_id with
 * provider=gridpane. That made those servers look "linked" to a cloud
 * provider nobody can poll, and when the import adopted an existing server
 * by IP it overwrote the real cloud provider_id. Existing GridPane rows are
 * moved over here; their provider_id is cleared so clockwork:reconcile-
 * provider can link the real cloud instance.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('servers', 'gridpane_server_id')) {
            Schema::table('servers', function (Blueprint $table) {
                $table->string('gridpane_server_id', 64)->nullable()->unique();
            });
        }

        DB::table('servers')
            ->where('provider', 'gridpane')
            ->whereNotNull('provider_id')
            ->whereNull('gridpane_server_id')
            ->update([
                'gridpane_server_id' => DB::raw('provider_id'),
                'provider_id' => null,
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('servers', 'gridpane_server_id')) {
            return;
        }

        DB::table('servers')
            ->where('provider', 'gridpane')
            ->whereNull('provider_id')
            ->whereNotNull('gridpane_server_id')
            ->update(['provider_id' => DB::raw('gridpane_server_id')]);

        Schema::table('servers', function (Blueprint $table) {
            $table->dropUnique(['gridpane_server_id']);
            $table->dropColumn('gridpane_server_id');
        });
    }
};
