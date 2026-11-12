<?php

use App\Models\BlockedIp;
use App\Models\ReviewQueueEntry;
use App\Models\Server;
use App\Models\Site;
use App\Services\Fail2ban\Fail2banClient;
use Illuminate\Support\Facades\Artisan;

describe('ProcessPendingBans command', function () {
    it('falls back to site server and backfills server_id when review entry server_id is null', function () {
        $server = Server::factory()->create(['name' => 'shared-host.clockworkwp.com']);
        $site = Site::factory()->create([
            'domain' => 'lockout-site.example.com',
            'server_id' => $server->id,
        ]);

        $entry = ReviewQueueEntry::factory()->create([
            'ip' => '203.0.113.50',
            'server_id' => null,
            'site_id' => $site->id,
            'status' => ReviewQueueEntry::STATUS_QUEUED_FOR_BAN,
            'decided_at' => now(),
            'decided_by' => 'auto-repeat',
        ]);

        $this->mock(Fail2banClient::class, function ($mock) use ($server) {
            $mock->shouldReceive('banIp')
                ->once()
                ->withArgs(fn ($s, $ip) => $s->id === $server->id && $ip === '203.0.113.50')
                ->andReturn([
                    'ok' => true,
                    'message' => 'Banned 203.0.113.50',
                    'output' => '1',
                ]);
        });

        $this->artisan('clockwork:process-pending-bans')
            ->assertSuccessful();

        $entry->refresh();
        expect($entry->status)->toBe(ReviewQueueEntry::STATUS_APPROVED);
        expect($entry->server_id)->toBe($server->id);

        $blockedIp = BlockedIp::query()->where('ip', '203.0.113.50')->first();
        expect($blockedIp)->not->toBeNull();
        expect($blockedIp->server_id)->toBe($server->id);
    });

    it('marks entry as failed if neither server nor site server can be found', function () {
        $entry = ReviewQueueEntry::factory()->create([
            'ip' => '192.0.2.99',
            'server_id' => null,
            'site_id' => null,
            'status' => ReviewQueueEntry::STATUS_QUEUED_FOR_BAN,
            'decided_at' => now(),
        ]);

        $this->artisan('clockwork:process-pending-bans')
            ->assertSuccessful();

        $entry->refresh();
        expect($entry->status)->toBe(ReviewQueueEntry::STATUS_FAILED);
        expect($entry->reason)->toContain('server record missing at process time');
    });
});

describe('ProcessPendingBans claims', function () {
    it('never bans an entry twice when two runs overlap', function () {
        $server = Server::factory()->create();
        foreach (['203.0.113.60', '203.0.113.61'] as $i => $ip) {
            ReviewQueueEntry::factory()->create(['ip' => $ip, 'server_id' => $server->id, 'status' => ReviewQueueEntry::STATUS_QUEUED_FOR_BAN, 'decided_at' => now()->addSeconds($i)]);
        }

        $calls = [];
        $nested = false;
        $this->mock(Fail2banClient::class)->shouldReceive('banIp')->andReturnUsing(function ($s, $ip) use (&$calls, &$nested) {
            $calls[] = $ip;
            // A second scheduler tick starts while the first is still banning.
            if (! $nested) {
                $nested = true;
                Artisan::call('clockwork:process-pending-bans');
            }

            return ['ok' => true, 'output' => '1', 'message' => 'ok'];
        });

        $this->artisan('clockwork:process-pending-bans')->assertSuccessful();

        expect($calls)->toHaveCount(2)
            ->and(array_unique($calls))->toHaveCount(2)
            ->and(BlockedIp::query()->count())->toBe(2)
            ->and(ReviewQueueEntry::query()->pluck('status')->unique()->all())->toBe([ReviewQueueEntry::STATUS_APPROVED]);
    });

    it('leaves a fresh claim alone and takes over a stale one', function () {
        $server = Server::factory()->create();
        $fresh = ReviewQueueEntry::factory()->create(['ip' => '203.0.113.62', 'server_id' => $server->id, 'status' => ReviewQueueEntry::STATUS_PROCESSING, 'decided_at' => now()]);
        $stale = ReviewQueueEntry::factory()->create(['ip' => '203.0.113.63', 'server_id' => $server->id, 'status' => ReviewQueueEntry::STATUS_PROCESSING, 'decided_at' => now()]);
        ReviewQueueEntry::query()->whereKey($stale->id)->update(['updated_at' => now()->subMinutes(30)]);

        $this->mock(Fail2banClient::class)->shouldReceive('banIp')->once()->withArgs(fn ($s, $ip) => $ip === '203.0.113.63')->andReturn(['ok' => true, 'output' => '1', 'message' => 'ok']);

        $this->artisan('clockwork:process-pending-bans')->assertSuccessful();

        expect($fresh->fresh()->status)->toBe(ReviewQueueEntry::STATUS_PROCESSING)
            ->and($stale->fresh()->status)->toBe(ReviewQueueEntry::STATUS_APPROVED);
    });
});
