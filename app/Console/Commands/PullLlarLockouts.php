<?php

namespace App\Console\Commands;

use App\Models\BlockedIp;
use App\Models\ReviewQueueEntry;
use App\Models\Server;
use App\Models\Site;
use App\Services\Chat\ChatNotifier;
use App\Services\Fail2ban\Fail2banClient;
use App\Services\Fail2ban\IgnoreIpMatcher;
use App\Services\Fail2ban\SiteReportedIpFilter;
use App\Services\Ingest\IngestScheduleGate;
use App\Services\Llar\LlarLockoutPuller;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class PullLlarLockouts extends Command
{
    protected $signature = 'clockwork:pull-llar-lockouts
        {--server= : Limit to a single server (id, name, or hostname)}
        {--dry-run : Read LLAR data and log decisions, but do not ban or queue}';

    protected $aliases = ['clockwork:pull-lockouts'];

    protected $description = 'Pull active Gatekeeper and legacy LLAR lockouts per site. Auto-ban or queue for review based on per-server toggle.';

    public function handle(LlarLockoutPuller $puller, Fail2banClient $fail2ban, IgnoreIpMatcher $ignoreMatcher, IngestScheduleGate $gate, ChatNotifier $chat): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $servers = $this->resolveServers();
        $serverlessSites = $this->resolveServerlessSites();

        if ($servers->isEmpty() && $serverlessSites->isEmpty()) {
            $this->warn('No servers matched.');

            return self::SUCCESS;
        }

        $totals = [
            'servers' => 0,
            'sites' => 0,
            'lockouts' => 0,
            'queued' => 0,
            'auto_banned' => 0,
            'skipped_existing' => 0,
            'filtered_protected' => 0,
            'errors' => 0,
        ];

        foreach ($servers as $server) {
            $totals['servers']++;
            $perServer = $this->pullForServer($server, $puller, $fail2ban, $ignoreMatcher, $dryRun, $chat);

            foreach (['sites', 'lockouts', 'queued', 'auto_banned', 'skipped_existing', 'filtered_protected', 'errors'] as $k) {
                $totals[$k] += $perServer[$k];
            }
        }

        foreach ($serverlessSites as $site) {
            $totals['sites']++;
            // Serverless sites (e.g. Pressable) have no fail2ban server, so auto_ban is always false.
            $this->pullForSiteSafely(null, $site, $puller, $fail2ban, $ignoreMatcher, false, $dryRun, $chat, $totals);
        }

        $msg = sprintf(
            'llar.pull complete: servers=%d sites=%d lockouts=%d queued=%d auto_banned=%d skipped_existing=%d filtered_protected=%d errors=%d%s',
            $totals['servers'],
            $totals['sites'],
            $totals['lockouts'],
            $totals['queued'],
            $totals['auto_banned'],
            $totals['skipped_existing'],
            $totals['filtered_protected'],
            $totals['errors'],
            $dryRun ? ' (dry-run)' : '',
        );
        Log::info($msg);
        $this->info($msg);

        if (! $dryRun) {
            $gate->recordRun(IngestScheduleGate::SOURCE_LLAR);
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Server>
     */
    private function resolveServers(): Collection
    {
        $q = Server::query()
            ->monitored()
            ->whereHas('sites', fn ($qq) => $qq->where('is_wordpress', true)->where(function ($w) {
                $w->whereNotNull('db_password')
                    ->orWhere(function ($g) {
                        $g->where('companion_installed', true)
                            ->whereJsonContains('companion_capabilities', 'gatekeeper');
                    });
            }));

        if ($needle = $this->option('server')) {
            $q->where(function ($q) use ($needle) {
                $q->where('id', $needle)
                    ->orWhere('name', $needle)
                    ->orWhere('hostname', $needle);
            });
        }

        return $q->orderBy('name')->get();
    }

    /**
     * @return Collection<int, Site>
     */
    private function resolveServerlessSites(): Collection
    {
        if ($this->option('server')) {
            return new Collection;
        }

        return Site::query()
            ->whereNull('server_id')
            ->where('is_wordpress', true)
            ->where('companion_installed', true)
            ->whereJsonContains('companion_capabilities', 'gatekeeper')
            ->orderBy('domain')
            ->get();
    }

    /**
     * @return array{sites: int, lockouts: int, queued: int, auto_banned: int, skipped_existing: int, filtered_protected: int, errors: int}
     */
    private function pullForServer(Server $server, LlarLockoutPuller $puller, Fail2banClient $fail2ban, IgnoreIpMatcher $ignoreMatcher, bool $dryRun, ChatNotifier $chat): array
    {
        $stats = ['sites' => 0, 'lockouts' => 0, 'queued' => 0, 'auto_banned' => 0, 'skipped_existing' => 0, 'filtered_protected' => 0, 'errors' => 0];

        $autoBan = (bool) $server->auto_ban_llar;
        $sites = $server->sites()
            ->where('is_wordpress', true)
            ->where(function ($w) {
                $w->whereNotNull('db_password')
                    ->orWhere(function ($g) {
                        $g->where('companion_installed', true)
                            ->whereJsonContains('companion_capabilities', 'gatekeeper');
                    });
            })
            ->orderBy('domain')
            ->get();

        /** @var Site $site */
        foreach ($sites as $site) {
            $stats['sites']++;
            $this->pullForSiteSafely($server, $site, $puller, $fail2ban, $ignoreMatcher, $autoBan, $dryRun, $chat, $stats);
        }

        if (! $dryRun) {
            $server->forceFill(['last_llar_pull_at' => Carbon::now()])->save();
        }

        return $stats;
    }

    /**
     * One site's failure (bad data, a DB error writing its rows) must not stop
     * the pull for every site after it, on every run.
     *
     * @param  array<string, int>  $stats
     */
    private function pullForSiteSafely(
        ?Server $server,
        Site $site,
        LlarLockoutPuller $puller,
        Fail2banClient $fail2ban,
        IgnoreIpMatcher $ignoreMatcher,
        bool $autoBan,
        bool $dryRun,
        ChatNotifier $chat,
        array &$stats,
    ): void {
        try {
            $this->pullForSite($server, $site, $puller, $fail2ban, $ignoreMatcher, $autoBan, $dryRun, $chat, $stats);
        } catch (\Throwable $e) {
            $stats['errors']++;
            Log::warning('llar.pull.site_aborted', [
                'server' => $server?->name,
                'site' => $site->domain,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function pullForSite(
        ?Server $server,
        Site $site,
        LlarLockoutPuller $puller,
        Fail2banClient $fail2ban,
        IgnoreIpMatcher $ignoreMatcher,
        bool $autoBan,
        bool $dryRun,
        ChatNotifier $chat,
        array &$stats,
    ): void {
        $serverName = $server ? $server->name : ($site->hosting_provider ?? 'serverless');

        try {
            $lockouts = $puller->activeLockouts($site);
        } catch (\Throwable $e) {
            $stats['errors']++;
            Log::warning('llar.pull.site_failed', [
                'server' => $serverName,
                'site' => $site->domain,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $lockouts = app(SiteReportedIpFilter::class)->filter($lockouts, $site, 'llar');

        foreach ($lockouts as $lockout) {
            $stats['lockouts']++;

            if ($protectedReason = $ignoreMatcher->reason($lockout['ip'])) {
                $stats['filtered_protected']++;
                // debug, not info — this re-fires for every still-active
                // protected IP on every pull with no new information each
                // time (628k lines observed from this alone).
                Log::debug('llar.lockout.filtered_protected', [
                    'server' => $serverName,
                    'site' => $site->domain,
                    'ip' => $lockout['ip'],
                    'reason' => $protectedReason,
                ]);

                continue;
            }

            try {
                $action = $this->processLockout($server, $site, $lockout, $autoBan, $dryRun, $fail2ban, $chat, $stats);
            } catch (\Throwable $e) {
                $stats['errors']++;
                Log::warning('llar.lockout.failed', [
                    'server' => $serverName,
                    'site' => $site->domain,
                    'ip' => $lockout['ip'],
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            // activeLockouts() returns every lockout still active on the
            // site, not just new ones — logging unconditionally here
            // re-logged the same standing lockouts on every 5-15 min
            // pull. Sites with large lockout tables (e.g. one site alone
            // produced 863k lines) turned laravel.log into pure noise.
            // Only log actions that represent a genuinely new event.
            if (! in_array($action, ['skipped_active_ban', 'incremented_existing', 'skipped_queued_for_ban'], true)) {
                Log::info('llar.lockout', [
                    'server' => $serverName,
                    'site' => $site->domain,
                    'ip' => $lockout['ip'],
                    'unlock_at' => $lockout['unlock_at']?->toIso8601String(),
                    'source' => $lockout['source_table'],
                    'action' => $action,
                    'auto_ban' => $autoBan,
                    'dry_run' => $dryRun,
                ]);
            }
        }
    }

    /**
     * @param  array{ip: string, unlock_at: ?Carbon, source_table: string}  $lockout
     * @param  array<string, int>  $stats
     */
    private function processLockout(
        ?Server $server,
        Site $site,
        array $lockout,
        bool $autoBan,
        bool $dryRun,
        Fail2banClient $fail2ban,
        ChatNotifier $chat,
        array &$stats,
    ): string {
        $ip = $lockout['ip'];

        // De-dupe: skip if we already have an active ban OR a pending review entry
        // for this IP on this server (or site/global if server is null). Anchor on server
        // (not site) because fail2ban bans are server-scoped — once banned for one site
        // on this box, it's banned for all.
        $hasActiveBan = BlockedIp::query()
            ->where('ip', $ip)
            ->where(function ($q) use ($server) {
                if ($server) {
                    $q->where('server_id', $server->id);
                } else {
                    $q->whereNull('server_id');
                }
            })
            ->whereNull('unbanned_at')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->exists();

        if ($hasActiveBan) {
            $stats['skipped_existing']++;

            return 'skipped_active_ban';
        }

        // Don't re-create or bump if the entry is already queued for ban — it's about to
        // be processed off the request path. Pending is the only state we mutate.
        $hasOpenEntry = ReviewQueueEntry::query()
            ->where('ip', $ip)
            ->where(function ($q) use ($server) {
                if ($server) {
                    $q->where('server_id', $server->id);
                } else {
                    $q->whereNull('server_id');
                }
            })
            ->whereIn('status', [
                ReviewQueueEntry::STATUS_PENDING,
                ReviewQueueEntry::STATUS_QUEUED_FOR_BAN,
                ReviewQueueEntry::STATUS_PROCESSING,
            ])
            ->first();

        if ($hasOpenEntry) {
            if (! $dryRun && $hasOpenEntry->status === ReviewQueueEntry::STATUS_PENDING) {
                $this->bumpExistingEntry($hasOpenEntry, $site, $lockout);
            }
            $stats['skipped_existing']++;

            return $hasOpenEntry->status === ReviewQueueEntry::STATUS_PENDING
                ? 'incremented_existing'
                : 'skipped_queued_for_ban';
        }

        if ($dryRun) {
            return $autoBan ? 'would_auto_ban' : 'would_queue';
        }

        if ($autoBan && $server) {
            $result = $fail2ban->banIp($server, $ip);
            if (! $result['ok']) {
                $stats['errors']++;
                Log::warning('llar.auto_ban.fail2ban_failed', [
                    'server' => $server->name,
                    'site' => $site->domain,
                    'ip' => $ip,
                    'message' => $result['message'],
                    'output' => $result['output'],
                ]);

                // Fail-open: queue for review so the human sees it.
                $this->queueEntry($server, $site, $lockout, "auto-ban attempted but fail2ban failed: {$result['message']}");
                $stats['queued']++;

                return 'auto_ban_failed_queued';
            }

            $blocked = BlockedIp::create([
                'ip' => $ip,
                'server_id' => $server->id,
                'site_id' => $site->id,
                'source' => BlockedIp::SOURCE_LLAR,
                'reason' => $this->reasonText($lockout),
                'llm_verdict' => null,
                'llm_reasoning' => null,
                'decision' => BlockedIp::DECISION_AUTO,
                'decided_by' => 'llar-auto',
                'banned_at' => $bannedAt = Carbon::now(),
                'expires_at' => Fail2banClient::banExpiresAt($bannedAt),
                'unbanned_at' => null,
            ]);

            $chat->ipBlocked($blocked);

            $stats['auto_banned']++;

            return 'auto_banned';
        }

        $this->queueEntry($server, $site, $lockout, $this->reasonText($lockout));
        $stats['queued']++;

        return 'queued';
    }

    /**
     * @param  array{ip: string, unlock_at: ?Carbon, source_table: string}  $lockout
     */
    private function queueEntry(?Server $server, Site $site, array $lockout, string $reason): void
    {
        ReviewQueueEntry::create([
            'ip' => $lockout['ip'],
            'server_id' => $server?->id,
            'site_id' => $site->id,
            // Review queue / auto_ban_llar / fail2ban stay on SOURCE_LLAR for now (less UI churn).
            // Note: Lockout rows may now be native Gatekeeper lockouts.
            'source' => ReviewQueueEntry::SOURCE_LLAR,
            'reason' => $reason,
            'llm_verdict' => null,
            'llm_reasoning' => null,
            'llm_score' => null,
            'evidence' => [
                'unlock_at' => $lockout['unlock_at']?->toIso8601String(),
                'source_table' => $lockout['source_table'],
                'site_domain' => $site->domain,
                'occurrences' => 1,
                'event_keys' => [ReviewQueueEntry::lockoutEventKey($site->id, $lockout['unlock_at'])],
                'sites_seen' => [$site->domain],
                'first_seen_at' => Carbon::now()->toIso8601String(),
                'last_seen_at' => Carbon::now()->toIso8601String(),
            ],
            'status' => ReviewQueueEntry::STATUS_PENDING,
        ]);
    }

    /**
     * @param  array{ip: string, unlock_at: ?Carbon, source_table: string}  $lockout
     */
    private function bumpExistingEntry(ReviewQueueEntry $entry, Site $site, array $lockout): void
    {
        // Only a lockout with a new unlock time (or on another site) is a new
        // event; the same still-active lockout comes back on every pull.
        $evidence = ReviewQueueEntry::withLockoutEvent(
            $entry->evidence ?? [],
            ReviewQueueEntry::lockoutEventKey($site->id, $lockout['unlock_at']),
        );

        $sites = $evidence['sites_seen'] ?? [];
        if (! in_array($site->domain, $sites, true)) {
            $sites[] = $site->domain;
        }
        $evidence['sites_seen'] = $sites;
        $evidence['last_seen_at'] = Carbon::now()->toIso8601String();

        // Refresh unlock_at to the latest sighting's unlock window — the most useful one
        // for the human reviewer is the most recent.
        if ($lockout['unlock_at']) {
            $evidence['unlock_at'] = $lockout['unlock_at']->toIso8601String();
        }

        $entry->update(['evidence' => $evidence]);
    }

    /**
     * @param  array{ip: string, unlock_at: ?Carbon, source_table: string}  $lockout
     */
    private function reasonText(array $lockout): string
    {
        $unlock = $lockout['unlock_at']?->diffForHumans() ?? 'no expiry recorded';
        $source = $lockout['source_table'] ?? '';
        $isGatekeeper = str_contains($source, 'clockwork_lockouts');

        $name = $isGatekeeper ? 'Gatekeeper' : 'Limit Login Attempts Reloaded';

        return "Locked out by {$name}. Plugin lockout {$unlock}.";
    }
}
