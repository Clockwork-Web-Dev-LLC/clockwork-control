<?php

use App\Models\ReviewQueueEntry;
use App\Models\Server;
use App\Models\Site;
use App\Services\Fail2ban\Fail2banClient;
use App\Services\Fail2ban\IgnoreIpMatcher;
use App\Services\Llar\LlarLockoutPuller;
use App\Services\Wordfence\WordfenceBlocksPuller;
use App\Support\Settings;
use Illuminate\Support\Carbon;

/*
| The lockout pullers return every lockout that is still active on every
| pull. Seeing the same lockout on a second pull is not a second lockout,
| so it must not push an IP over the auto-approve "repeat offender"
| threshold. A lockout with a new unlock/expiry time, or on another site,
| is a new event.
*/

/**
 * @return array{0: Server, 1: Site}
 */
function repeatOffenderPullableServer(): array
{
    $server = Server::factory()->create(['is_ignored' => false, 'auto_ban_llar' => false, 'auto_ban_wordfence' => false]);
    $site = Site::factory()->for($server)->create(['is_wordpress' => true, 'db_password' => 'db-secret']);

    return [$server, $site];
}

beforeEach(function () {
    app(Settings::class)->put('auto_approve_repeats_enabled', true);
    $this->mock(IgnoreIpMatcher::class)->shouldReceive('reason')->andReturn(null);
    $this->mock(Fail2banClient::class)->shouldNotReceive('banIp');
});

describe('LLAR / Gatekeeper lockouts', function () {
    it('counts one still-active lockout seen on two pulls as one event, so it is not auto-approved', function () {
        repeatOffenderPullableServer();
        $unlock = Carbon::now()->addMinutes(20)->startOfSecond();
        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn([
            ['ip' => '203.0.113.70', 'unlock_at' => $unlock->copy(), 'source_table' => 'clockwork_lockouts'],
        ]);

        $this->artisan('clockwork:pull-llar-lockouts')->assertSuccessful();
        $this->artisan('clockwork:pull-llar-lockouts')->assertSuccessful();
        $this->artisan('clockwork:auto-approve-repeats')->assertSuccessful();

        $entry = ReviewQueueEntry::query()->where('ip', '203.0.113.70')->sole();
        expect($entry->status)->toBe(ReviewQueueEntry::STATUS_PENDING)
            ->and($entry->evidence['occurrences'])->toBe(1)
            ->and($entry->distinctLockoutEvents())->toBe(1);
    });

    it('counts a second lockout with a new unlock time as a new event and auto-approves', function () {
        repeatOffenderPullableServer();
        $this->mock(LlarLockoutPuller::class)->shouldReceive('activeLockouts')->andReturn(
            [['ip' => '203.0.113.71', 'unlock_at' => Carbon::now()->addMinutes(20), 'source_table' => 'clockwork_lockouts']],
            [['ip' => '203.0.113.71', 'unlock_at' => Carbon::now()->addMinutes(80), 'source_table' => 'clockwork_lockouts']],
        );

        $this->artisan('clockwork:pull-llar-lockouts')->assertSuccessful();
        $this->artisan('clockwork:pull-llar-lockouts')->assertSuccessful();
        $this->artisan('clockwork:auto-approve-repeats')->assertSuccessful();

        $entry = ReviewQueueEntry::query()->where('ip', '203.0.113.71')->sole();
        expect($entry->evidence['occurrences'])->toBe(2)
            ->and($entry->status)->toBe(ReviewQueueEntry::STATUS_QUEUED_FOR_BAN);
    });
});

describe('Wordfence blocks', function () {
    it('counts one still-active block seen on two pulls as one event', function () {
        repeatOffenderPullableServer();
        $expires = Carbon::now()->addHour()->startOfSecond();
        $this->mock(WordfenceBlocksPuller::class)->shouldReceive('activeBlocks')->andReturn([
            ['ip' => '203.0.113.72', 'expires_at' => $expires->copy(), 'source_table' => 'wp_wfBlocks7', 'reason' => 'brute force', 'type' => 'brute'],
        ]);

        $this->artisan('clockwork:pull-wordfence-blocks')->assertSuccessful();
        $this->artisan('clockwork:pull-wordfence-blocks')->assertSuccessful();
        $this->artisan('clockwork:auto-approve-repeats')->assertSuccessful();

        $entry = ReviewQueueEntry::query()->where('ip', '203.0.113.72')->sole();
        expect($entry->status)->toBe(ReviewQueueEntry::STATUS_PENDING)
            ->and($entry->evidence['occurrences'])->toBe(1);
    });
});

describe('ReviewQueueEntry::withLockoutEvent', function () {
    it('restarts the count on an entry written before event keys were tracked', function () {
        $evidence = ReviewQueueEntry::withLockoutEvent(['occurrences' => 7], 'k1');

        expect($evidence['occurrences'])->toBe(1)
            ->and($evidence['event_keys'])->toBe(['k1']);
    });

    it('keeps only the most recent event keys', function () {
        $evidence = ['occurrences' => 1, 'event_keys' => ['k0']];
        for ($i = 1; $i <= ReviewQueueEntry::MAX_EVENT_KEYS + 5; $i++) {
            $evidence = ReviewQueueEntry::withLockoutEvent($evidence, 'k'.$i);
        }

        expect($evidence['event_keys'])->toHaveCount(ReviewQueueEntry::MAX_EVENT_KEYS)
            ->and($evidence['occurrences'])->toBe(ReviewQueueEntry::MAX_EVENT_KEYS + 6);
    });
});
