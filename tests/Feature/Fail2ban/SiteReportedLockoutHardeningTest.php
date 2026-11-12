<?php

use App\Models\BlockedIp;
use App\Models\ReviewQueueEntry;
use App\Models\Server;
use App\Models\Site;
use App\Services\Chat\ChatNotifier;
use App\Services\Cloudflare\CloudflareDetector;
use App\Services\Fail2ban\Fail2banClient;
use App\Services\Fail2ban\HostnameResolver;
use App\Services\Fail2ban\IgnoreIpListBuilder;
use App\Services\Fail2ban\IgnoreIpMatcher;
use App\Services\Llar\LlarLockoutPuller;
use App\Services\Wordfence\WordfenceBlocksPuller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/*
| Lockout rows come from the sites themselves and are not trusted: every
| accepted row can become an all-ports ban. Control validates and caps them
| independently of what the plugins do, keeps one bad row or one bad site
| from aborting the whole pull, and never lets a site get Control or a fleet
| server banned.
*/

/**
 * @return array{0: Server, 1: Site}
 */
function hardeningPullableServer(array $serverOverrides = [], array $siteOverrides = []): array
{
    $server = Server::factory()->create(array_merge(['is_ignored' => false, 'clockwork_jail_provisioned_at' => now()], $serverOverrides));
    $site = Site::factory()->for($server)->create(array_merge(['is_wordpress' => true, 'db_password' => 'db-secret'], $siteOverrides));

    return [$server, $site];
}

function hardeningLockout(string $ip, int $minutes = 20): array
{
    return ['ip' => $ip, 'unlock_at' => Carbon::now()->addMinutes($minutes), 'source_table' => 'clockwork_lockouts'];
}

afterEach(function () {
    HostnameResolver::stopFaking();
});

describe('LLAR / Gatekeeper pull', function () {
    beforeEach(function () {
        $this->mock(ChatNotifier::class)->shouldReceive('ipBlocked')->andReturn(true);
    });

    it('drops rows whose ip is not a valid public address, including one too long for the column', function () {
        hardeningPullableServer();
        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn([
            hardeningLockout('not-an-ip'),
            hardeningLockout(str_repeat('a', 60)),
            hardeningLockout('10.0.0.8'),
            hardeningLockout('127.0.0.1'),
            hardeningLockout(' 198.51.100.200 '),
        ]);
        $this->mock(Fail2banClient::class)->shouldNotReceive('banIp');

        $this->artisan('clockwork:pull-llar-lockouts')
            ->expectsOutputToContain('lockouts=1 queued=1')
            ->assertSuccessful();

        expect(ReviewQueueEntry::query()->pluck('ip')->all())->toBe(['198.51.100.200']);
    });

    it('accepts at most the configured number of rows per site per pull and logs the overflow', function () {
        config()->set('clockwork.bans.max_lockouts_per_site', 2);
        Log::spy();
        hardeningPullableServer();
        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn([
            hardeningLockout('198.51.100.201'),
            hardeningLockout('198.51.100.202'),
            hardeningLockout('198.51.100.203'),
        ]);
        $this->mock(Fail2banClient::class)->shouldNotReceive('banIp');

        $this->artisan('clockwork:pull-llar-lockouts')->assertSuccessful();

        expect(ReviewQueueEntry::query()->count())->toBe(2);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => $msg === 'llar.pull.per_site_cap_exceeded' && ($ctx['dropped'] ?? null) === 1)->once();
    });

    it('keeps going past a lockout that throws, and past a site whose processing throws', function () {
        [$serverA] = hardeningPullableServer(['name' => 'a-server', 'auto_ban_llar' => true]);
        [$serverB] = hardeningPullableServer(['name' => 'b-server', 'auto_ban_llar' => true]);

        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn(
            [hardeningLockout('198.51.100.210'), hardeningLockout('198.51.100.211')],
            [hardeningLockout('198.51.100.212')],
        );
        $this->mock(Fail2banClient::class, function ($mock) {
            $mock->shouldReceive('banIp')->withArgs(fn ($s, $ip) => $ip === '198.51.100.210')->andThrow(new RuntimeException('SSH exploded'));
            $mock->shouldReceive('banIp')->andReturn(['ok' => true, 'output' => "1\n", 'message' => 'ok']);
        });

        $this->artisan('clockwork:pull-llar-lockouts')
            ->expectsOutputToContain('errors=1')
            ->assertSuccessful();

        expect(BlockedIp::query()->orderBy('ip')->pluck('ip')->all())->toBe(['198.51.100.211', '198.51.100.212'])
            ->and($serverB->refresh()->last_llar_pull_at)->not->toBeNull()
            ->and($serverA->refresh()->last_llar_pull_at)->not->toBeNull();
    });
});

describe('Wordfence pull', function () {
    it('drops invalid IPs and survives a block that throws', function () {
        hardeningPullableServer(['auto_ban_wordfence' => true]);
        $this->mock(ChatNotifier::class)->shouldReceive('ipBlocked')->andReturn(true);
        $this->mock(WordfenceBlocksPuller::class)->shouldReceive('activeBlocks')->andReturn([
            ['ip' => str_repeat('9', 50), 'expires_at' => null, 'source_table' => 'wp_wfBlocks7', 'reason' => null, 'type' => 'brute'],
            ['ip' => '198.51.100.220', 'expires_at' => null, 'source_table' => 'wp_wfBlocks7', 'reason' => null, 'type' => 'brute'],
            ['ip' => '198.51.100.221', 'expires_at' => null, 'source_table' => 'wp_wfBlocks7', 'reason' => null, 'type' => 'brute'],
        ]);
        $this->mock(Fail2banClient::class, function ($mock) {
            $mock->shouldReceive('banIp')->withArgs(fn ($s, $ip) => $ip === '198.51.100.220')->andThrow(new RuntimeException('SSH exploded'));
            $mock->shouldReceive('banIp')->andReturn(['ok' => true, 'output' => "1\n", 'message' => 'ok']);
        });

        $this->artisan('clockwork:pull-wordfence-blocks')
            ->expectsOutputToContain('blocks=2 queued=0 auto_banned=1')
            ->assertSuccessful();

        expect(BlockedIp::query()->pluck('ip')->all())->toBe(['198.51.100.221']);
    });
});

describe('fail2ban ignore list', function () {
    beforeEach(function () {
        $this->mock(CloudflareDetector::class, function ($mock) {
            $mock->shouldReceive('ranges')->andReturn(['173.245.48.0/20']);
            $mock->shouldReceive('rangesV6')->andReturn(['2400:cb00::/32']);
        });
    });

    it('includes Control egress IPs from config, IPv4 and IPv6, and skips junk entries', function () {
        config()->set('clockwork.bans.control_egress_ips', ['203.0.113.40', '2001:db8:40::1', 'nonsense', '0.0.0.0/0']);

        $entries = app(IgnoreIpListBuilder::class)->build();

        expect($entries)->toContain('203.0.113.40')
            ->toContain('2001:db8:40::1')
            ->not->toContain('nonsense')
            ->not->toContain('0.0.0.0/0');

        $matcher = app(IgnoreIpMatcher::class);
        expect($matcher->matches('203.0.113.40'))->toBeTrue()
            ->and($matcher->matches('2001:DB8:40:0::1'))->toBeTrue();
    });

    it('resolves fleet servers recorded by DNS name and tolerates names that do not resolve', function () {
        Server::factory()->create(['hostname' => 'web1.example.net', 'is_ignored' => false]);
        Server::factory()->create(['hostname' => 'gone.example.net', 'is_ignored' => false]);
        HostnameResolver::fake(['web1.example.net' => ['198.51.100.240', '2001:db8:41::2']]);

        $entries = app(IgnoreIpListBuilder::class)->build();

        expect($entries)->toContain('198.51.100.240')->toContain('2001:db8:41::2')
            ->and(app(IgnoreIpMatcher::class)->reason('198.51.100.240'))->not->toBeNull();
    });

    it('refuses to queue or ban a lockout reported against Control itself', function () {
        config()->set('clockwork.bans.control_egress_ips', ['203.0.113.41']);
        hardeningPullableServer(['auto_ban_llar' => true]);
        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn([hardeningLockout('203.0.113.41')]);

        $this->artisan('clockwork:pull-llar-lockouts')
            ->expectsOutputToContain('filtered_protected=1')
            ->assertSuccessful();

        expect(BlockedIp::query()->count())->toBe(0)
            ->and(ReviewQueueEntry::query()->count())->toBe(0);
    });
});
