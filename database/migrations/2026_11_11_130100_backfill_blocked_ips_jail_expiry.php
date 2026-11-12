<?php

use App\Services\Fail2ban\Fail2banClient;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every ban Control issues goes into the fail2ban `clockwork` jail, which
 * releases it after the jail bantime. Bans from the manual, review-queue,
 * LLAR/Gatekeeper and Wordfence paths used to be stored with expires_at
 * NULL, so the dashboard and the "already banned" checks kept treating them
 * as live for up to the whole retention period, and a returning attacker
 * was skipped instead of being banned again.
 *
 * Give those rows the expiry the jail actually applied. Only rows tied to a
 * server are touched: a row with no server_id never reached a jail (there
 * was nothing to ban it on), so it has no firewall expiry to record. Rows
 * already lifted (unbanned_at set) are left alone too.
 */
return new class extends Migration
{
    public function up(): void
    {
        $seconds = Fail2banClient::JAIL_BANTIME_SECONDS;
        $expression = DB::getDriverName() === 'mysql'
            ? "DATE_ADD(banned_at, INTERVAL {$seconds} SECOND)"
            : "datetime(banned_at, '+{$seconds} seconds')";

        // Chunked by id so a large table is never locked by one long UPDATE.
        DB::table('blocked_ips')
            ->select('id')
            ->whereNull('expires_at')
            ->whereNull('unbanned_at')
            ->whereNotNull('server_id')
            ->whereNotNull('banned_at')
            ->chunkById(1000, function ($rows) use ($expression) {
                DB::table('blocked_ips')
                    ->whereIn('id', $rows->pluck('id')->all())
                    ->whereNull('expires_at')
                    ->update(['expires_at' => DB::raw($expression)]);
            });
    }

    public function down(): void
    {
        // Data repair: the NULL expiries were wrong, so there is nothing to restore.
    }
};
