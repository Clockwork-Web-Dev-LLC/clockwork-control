<?php

use App\Models\BlockedIp;
use App\Models\ReviewQueueEntry;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Chat\ChatNotifier;
use App\Services\Fail2ban\Fail2banClient;
use App\Services\Fail2ban\IgnoreIpMatcher;
use App\Services\Llar\LlarLockoutPuller;
use App\Services\Wordfence\WordfenceBlocksPuller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| The clockwork jail releases every ban after Fail2banClient::JAIL_BANTIME_SECONDS.
| Every path that records a fail2ban ban must store that expiry, or the
| dashboard and the "already banned" de-dupe keep treating a released ban
| as live and skip a returning attacker.
*/

function jailExpiryBanSucceeds(): void
{
    test()->mock(Fail2banClient::class)
        ->shouldReceive('banIp')
        ->andReturn(['ok' => true, 'output' => "1\n", 'message' => 'ok']);
    test()->mock(ChatNotifier::class)->shouldReceive('ipBlocked')->andReturn(true);
}

function jailExpiryAssertRow(string $ip): BlockedIp
{
    $row = BlockedIp::query()->where('ip', $ip)->latest('id')->firstOrFail();
    expect($row->expires_at)->not->toBeNull()
        ->and((int) $row->banned_at->diffInSeconds($row->expires_at))->toBe(Fail2banClient::JAIL_BANTIME_SECONDS);

    return $row;
}

/**
 * @return array{0: Server, 1: Site}
 */
function jailExpiryPullableServer(array $serverOverrides = []): array
{
    $server = Server::factory()->create(array_merge(['is_ignored' => false, 'clockwork_jail_provisioned_at' => now()], $serverOverrides));
    $site = Site::factory()->for($server)->create(['is_wordpress' => true, 'db_password' => 'db-secret']);

    return [$server, $site];
}

describe('expires_at on every fail2ban ban', function () {
    it('is set by a manual ban', function () {
        $server = Server::factory()->create(['clockwork_jail_provisioned_at' => now()]);
        jailExpiryBanSucceeds();

        $this->actingAs(User::factory()->create())
            ->post(route('servers.ban', $server), ['ip' => '198.51.100.150'])
            ->assertRedirect();

        jailExpiryAssertRow('198.51.100.150');
    });

    it('is set by a review-queue approval', function () {
        $server = Server::factory()->create();
        $entry = ReviewQueueEntry::factory()->create(['ip' => '198.51.100.151', 'server_id' => $server->id, 'status' => ReviewQueueEntry::STATUS_PENDING]);
        jailExpiryBanSucceeds();

        $this->actingAs(User::factory()->create())->post(route('review-queue.approve', $entry))->assertRedirect();

        jailExpiryAssertRow('198.51.100.151');
    });

    it('is set by the pending-ban processor', function () {
        $server = Server::factory()->create();
        ReviewQueueEntry::factory()->create(['ip' => '198.51.100.152', 'server_id' => $server->id, 'status' => ReviewQueueEntry::STATUS_QUEUED_FOR_BAN, 'decided_at' => now()]);
        jailExpiryBanSucceeds();

        $this->artisan('clockwork:process-pending-bans')->assertSuccessful();

        jailExpiryAssertRow('198.51.100.152');
    });

    it('is set by an LLAR auto-ban', function () {
        [, $site] = jailExpiryPullableServer(['auto_ban_llar' => true]);
        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn([
            ['ip' => '198.51.100.153', 'unlock_at' => Carbon::now()->addMinutes(20), 'source_table' => 'clockwork_lockouts'],
        ]);
        $this->mock(IgnoreIpMatcher::class)->shouldReceive('reason')->andReturn(null);
        jailExpiryBanSucceeds();

        $this->artisan('clockwork:pull-llar-lockouts')->assertSuccessful();

        jailExpiryAssertRow('198.51.100.153');
    });

    it('is set by a Wordfence auto-ban', function () {
        jailExpiryPullableServer(['auto_ban_wordfence' => true]);
        $this->mock(WordfenceBlocksPuller::class)->shouldReceive('activeBlocks')->andReturn([
            ['ip' => '198.51.100.154', 'expires_at' => Carbon::now()->addHour(), 'source_table' => 'wp_wfBlocks7', 'reason' => 'brute force', 'type' => 'brute'],
        ]);
        $this->mock(IgnoreIpMatcher::class)->shouldReceive('reason')->andReturn(null);
        jailExpiryBanSucceeds();

        $this->artisan('clockwork:pull-wordfence-blocks')->assertSuccessful();

        jailExpiryAssertRow('198.51.100.154');
    });
});

describe('after the jail has released a ban', function () {
    it('bans a returning attacker again instead of skipping it as already banned', function () {
        [$server, $site] = jailExpiryPullableServer(['auto_ban_llar' => true]);
        $this->travelTo(now()->subHours(25));
        BlockedIp::factory()->create([
            'ip' => '198.51.100.155', 'server_id' => $server->id, 'site_id' => $site->id,
            'banned_at' => now(), 'expires_at' => Fail2banClient::banExpiresAt(now()),
        ]);
        $this->travelBack();

        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn([
            ['ip' => '198.51.100.155', 'unlock_at' => Carbon::now()->addMinutes(20), 'source_table' => 'clockwork_lockouts'],
        ]);
        $this->mock(IgnoreIpMatcher::class)->shouldReceive('reason')->andReturn(null);
        jailExpiryBanSucceeds();

        $this->artisan('clockwork:pull-llar-lockouts')->assertSuccessful();

        expect(BlockedIp::query()->where('ip', '198.51.100.155')->count())->toBe(2);
    });

    it('no longer lists the ban on the Bans > Active tab or counts it', function () {
        mockIssueCounterZero();
        $server = Server::factory()->create();
        BlockedIp::factory()->create(['ip' => '198.51.100.156', 'server_id' => $server->id, 'banned_at' => now()->subDays(2), 'expires_at' => now()->subDay()]);
        BlockedIp::factory()->create(['ip' => '198.51.100.157', 'server_id' => $server->id, 'banned_at' => now(), 'expires_at' => now()->addDay()]);

        $this->actingAs(User::factory()->create())
            ->get(route('bans.active'))
            ->assertSuccessful()
            ->assertSee('198.51.100.157')
            ->assertDontSee('198.51.100.156')
            ->assertViewHas('activeBansCount', 1);
    });
});

describe('expiry backfill migration', function () {
    it('gives server-bound open rows the jail expiry and leaves everything else alone', function () {
        $server = Server::factory()->create();
        $bannedAt = Carbon::parse('2026-10-01 12:00:00');

        $open = BlockedIp::factory()->create(['server_id' => $server->id, 'banned_at' => $bannedAt, 'expires_at' => null]);
        $serverless = BlockedIp::factory()->create(['server_id' => null, 'banned_at' => $bannedAt, 'expires_at' => null]);
        $lifted = BlockedIp::factory()->create(['server_id' => $server->id, 'banned_at' => $bannedAt, 'expires_at' => null, 'unbanned_at' => $bannedAt->copy()->addHour()]);
        $alreadySet = BlockedIp::factory()->create(['server_id' => $server->id, 'source' => BlockedIp::SOURCE_EXPLOIT_SHIELD, 'banned_at' => $bannedAt, 'expires_at' => $bannedAt->copy()->addHours(3)]);

        $migration = require database_path('migrations/2026_11_11_130100_backfill_blocked_ips_jail_expiry.php');
        $migration->up();

        expect(Carbon::parse(DB::table('blocked_ips')->where('id', $open->id)->value('expires_at'))->equalTo($bannedAt->copy()->addDay()))->toBeTrue()
            ->and(DB::table('blocked_ips')->where('id', $serverless->id)->value('expires_at'))->toBeNull()
            ->and(DB::table('blocked_ips')->where('id', $lifted->id)->value('expires_at'))->toBeNull()
            ->and(Carbon::parse(DB::table('blocked_ips')->where('id', $alreadySet->id)->value('expires_at'))->equalTo($bannedAt->copy()->addHours(3)))->toBeTrue();
    });
});
