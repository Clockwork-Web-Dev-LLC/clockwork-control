<?php

namespace Modules\AiRemedy\Services;

use App\Models\AppSetting;
use App\Models\Server;
use App\Models\Site;
use App\Services\Chat\ChatNotifier;
use App\Services\Uptime\UptimeProbeResult;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\AiRemedy\Models\AiRemedyRun;
use Throwable;

class AiRemedyTriager
{
    public const MODE_WATCH = 'watch';

    public const MODE_INTERACTIVE = 'interactive';

    public const MODE_AUTO_HEAL = 'auto_heal';

    public function __construct(
        protected Settings $settings,
        protected OpenRouterClient $client,
        protected ServerTelemetryCollector $collector,
        protected RemedyExecutor $executor,
        protected CommandSafetyGuard $guard,
        protected RunApprovalPolicy $policy,
    ) {}

    /**
     * Get the active operating mode (default: watch).
     */
    public function getMode(): string
    {
        return (string) $this->settings->get('clockwork.ai_remedy.mode', self::MODE_WATCH);
    }

    /**
     * The mode as stored right now. Settings caches values for the life of
     * the process, and a watchdog sweep can run for many minutes, so an
     * operator switching Auto-Heal off mid-sweep must still stop the next
     * execution: read the row directly before acting.
     */
    public function currentMode(): string
    {
        try {
            $stored = AppSetting::query()->where('key', 'clockwork.ai_remedy.mode')->value('value');
        } catch (Throwable) {
            return self::MODE_WATCH;
        }

        return is_string($stored) && $stored !== '' ? $stored : self::MODE_WATCH;
    }

    /**
     * Run $triage while holding a per-target claim, so two overlapping sweeps
     * (or a sweep and a poll) cannot both pass the cooldown check and triage
     * the same server or site twice. The cooldown is re-checked inside the
     * claim; a second caller either fails to claim or sees the first run.
     *
     * @template T
     *
     * @param  callable(): T  $triage
     * @return T|null null when another triage holds the claim
     */
    protected function withTriageClaim(string $key, callable $triage): mixed
    {
        $lock = Cache::lock("ai-remedy:triage:{$key}", 900);
        if (! $lock->get()) {
            return null;
        }

        try {
            return $triage();
        } finally {
            $lock->release();
        }
    }

    /**
     * Create the run row. The cooldown is keyed on these rows, so if the full
     * row can't be saved (e.g. an oversized or unencodable value) a minimal
     * failed row is written instead: without any row the next sweep would
     * call the LLM again for the same incident every few minutes.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function recordRun(array $attributes): AiRemedyRun
    {
        // trigger_reason is a 255-character column and can quote a long process command line.
        $attributes['trigger_reason'] = mb_strimwidth(mb_scrub((string) ($attributes['trigger_reason'] ?? '')), 0, 255, '…');

        try {
            return AiRemedyRun::create($attributes);
        } catch (Throwable $e) {
            Log::warning('ai_remedy.run_record_failed', [
                'server_id' => $attributes['server_id'] ?? null,
                'site_id' => $attributes['site_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return AiRemedyRun::create([
                'trigger_type' => $attributes['trigger_type'],
                'status' => AiRemedyRun::STATUS_FAILED,
                'server_id' => $attributes['server_id'] ?? null,
                'site_id' => $attributes['site_id'] ?? null,
                'actor' => $attributes['actor'],
                'model_used' => $attributes['model_used'],
                'prompt_tokens' => $attributes['prompt_tokens'] ?? 0,
                'completion_tokens' => $attributes['completion_tokens'] ?? 0,
                'total_cost_usd' => $attributes['total_cost_usd'] ?? 0,
                'trigger_reason' => $attributes['trigger_reason'],
                'safety_tier' => AiRemedyRun::TIER_UNFIXABLE,
                'is_fixable' => false,
                'error_message' => 'The diagnosis could not be saved: '.mb_strimwidth(mb_scrub($e->getMessage()), 0, 500, '…'),
                'started_at' => $attributes['started_at'] ?? now(),
            ]);
        }
    }

    /**
     * Replace invalid UTF-8 in every string of a nested array.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function scrubUtf8(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if (is_string($value)) {
                $value = mb_scrub($value, 'UTF-8');
            }
        });

        return $data;
    }

    /**
     * Get the configured cooldown window in minutes (default: 30).
     */
    public function getCooldownMinutes(): int
    {
        return (int) $this->settings->get('clockwork.ai_remedy.cooldown_minutes', 30);
    }

    /**
     * Determine if a server has already been triaged within the cooldown window.
     */
    public function isServerInCooldown(Server $server, ?int $cooldownMinutes = null): bool
    {
        $cooldown = $cooldownMinutes ?? $this->getCooldownMinutes();

        return AiRemedyRun::where('server_id', $server->id)
            ->where('started_at', '>=', now()->subMinutes($cooldown))
            ->exists();
    }

    /**
     * Determine if a site has already been triaged within the cooldown window.
     */
    public function isSiteInCooldown(Site $site, ?int $cooldownMinutes = null): bool
    {
        $cooldown = $cooldownMinutes ?? $this->getCooldownMinutes();

        return AiRemedyRun::where('site_id', $site->id)
            ->where('started_at', '>=', now()->subMinutes($cooldown))
            ->exists();
    }

    /**
     * Triage a site outage automatically. In watch mode, purely analyzes and logs without executing commands.
     *
     * @param  array<string, mixed>|null  $sshDiagnosis
     */
    public function triageSiteDowntime(Site $site, UptimeProbeResult $probe, ?array $sshDiagnosis = null): ?AiRemedyRun
    {
        if (empty($this->client->getApiKey())) {
            return null;
        }

        return $this->withTriageClaim("site:{$site->id}", fn () => $this->runSiteDowntimeTriage($site, $probe, $sshDiagnosis));
    }

    /**
     * @param  array<string, mixed>|null  $sshDiagnosis
     */
    protected function runSiteDowntimeTriage(Site $site, UptimeProbeResult $probe, ?array $sshDiagnosis): ?AiRemedyRun
    {
        if ($this->isSiteInCooldown($site)) {
            return null;
        }

        $mode = $this->getMode();
        $server = $site->server;

        $telemetry = [
            'domain' => $site->domain,
            'status_code' => $probe->statusCode,
            'response_time_ms' => $probe->responseTimeMs,
            'error_message' => $probe->error,
            'site_user' => $site->site_user,
            'wp_path' => $site->wp_path,
            'server' => $server ? [
                'name' => $server->name,
                'hostname' => $server->hostname,
                'provider' => $server->provider,
                'vcpus' => $server->vcpus,
                'memory_mb' => $server->memory_mb,
            ] : null,
            'ssh_diagnostics' => $sshDiagnosis,
        ];
        $telemetry = self::scrubUtf8($telemetry);

        try {
            $analysis = $this->client->diagnoseSiteDowntime(
                $site->domain,
                $probe->statusCode ?? 0,
                $telemetry,
                $probe->error
            );

            $actor = match ($mode) {
                self::MODE_WATCH => 'watch_mode',
                self::MODE_INTERACTIVE => 'interactive',
                self::MODE_AUTO_HEAL => 'autonomous',
                default => 'watch_mode',
            };
            $status = $analysis['is_fixable'] ? AiRemedyRun::STATUS_ANALYZED : AiRemedyRun::STATUS_UNFIXABLE;

            $safety = $this->guard->evaluateBatch($analysis['commands'] ?? []);
            $effectiveTier = $safety['highest_tier'];

            $run = $this->recordRun([
                'trigger_type' => AiRemedyRun::TRIGGER_SITE_DOWNTIME,
                'status' => $status,
                'site_id' => $site->id,
                'server_id' => $server?->id,
                'actor' => $actor,
                'model_used' => $this->client->getModel(),
                'prompt_tokens' => $analysis['prompt_tokens'],
                'completion_tokens' => $analysis['completion_tokens'],
                'total_cost_usd' => $analysis['cost_usd'],
                'trigger_reason' => "Site {$site->domain} returned HTTP {$probe->statusCode}",
                'telemetry_snapshot' => $telemetry,
                'diagnosis_summary' => $analysis['summary'],
                'root_cause' => $analysis['root_cause'],
                'safety_tier' => $effectiveTier,
                'is_fixable' => (bool) ($analysis['is_fixable'] ?? true),
                'is_maintenance' => (bool) ($analysis['is_maintenance'] ?? false),
                'maintenance_type' => $analysis['maintenance_type'] ?? null,
                'proposed_commands' => $analysis['commands'],
                'before_metrics' => $telemetry,
                'started_at' => now(),
            ]);

            // In Auto-Heal mode ONLY: if Tier 1 safe verified by backend guard and every
            // command passes the review panel's checks (real site paths), auto-execute;
            // otherwise it falls through to the triaged notification for a human.
            if ($mode === self::MODE_AUTO_HEAL && $analysis['is_fixable'] && $effectiveTier === CommandSafetyGuard::TIER_1_SAFE && $safety['allowed'] && $this->policy->autoExecuteBlockedReason($run) === null && $this->currentMode() === self::MODE_AUTO_HEAL) {
                $this->executor->execute($run);
            } else {
                try {
                    if (app()->has(ChatNotifier::class)) {
                        app(ChatNotifier::class)->aiRemedyTriaged($run->fresh());
                    }
                } catch (Throwable $e) {
                    Log::warning('ai_remedy.triaged_notification_failed', [
                        'run_id' => $run->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $run;
        } catch (Throwable $e) {
            Log::warning('ai_remedy.site_triage_exception', [
                'site_id' => $site->id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Get the configured allowed maintenance process patterns.
     *
     * @return array<int, string>
     */
    public function getAllowedMaintenanceProcesses(): array
    {
        $raw = $this->settings->get('clockwork.ai_remedy.allowed_maintenance_processes');

        if (is_array($raw)) {
            return array_values(array_filter(array_map('trim', $raw)));
        }

        if (is_string($raw) && trim($raw) !== '') {
            return array_values(array_filter(array_map('trim', explode(',', strtolower($raw)))));
        }

        return ['rclone', 'mysqldump', 'logrotate', 'borgbackup', 'borg', 'gpbup', 'restic', 'duplicity'];
    }

    /**
     * Check if telemetry or AI analysis indicates recognized background maintenance.
     *
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, mixed>  $analysis
     * @return array{is_maintenance: bool, type: ?string}
     */
    public function detectMaintenance(array $telemetry, array $analysis): array
    {
        // 1. Check AI analysis flag
        if (! empty($analysis['is_maintenance'])) {
            return [
                'is_maintenance' => true,
                'type' => $analysis['maintenance_type'] ?? 'Scheduled Maintenance',
            ];
        }

        // 2. Check top CPU processes against configured allowed maintenance processes
        $allowedList = $this->getAllowedMaintenanceProcesses();
        $topProcesses = $telemetry['top_cpu'] ?? [];

        foreach ($topProcesses as $proc) {
            $cmd = strtolower($proc['command'] ?? '');
            $cpu = (float) ($proc['cpu_pct'] ?? 0);

            if ($cpu < 40.0) {
                continue;
            }

            foreach ($allowedList as $allowed) {
                if ($allowed !== '' && str_contains($cmd, $allowed)) {
                    $friendlyType = match ($allowed) {
                        'rclone' => 'SpinupWP Backup',
                        'mysqldump' => 'Database Backup',
                        'logrotate' => 'System Log Rotation',
                        'borg', 'borgbackup', 'gpbup' => 'GridPane Borg Backup',
                        'restic' => 'Restic Backup',
                        'duplicity' => 'Duplicity Backup',
                        default => ucfirst($allowed).' Maintenance',
                    };

                    return [
                        'is_maintenance' => true,
                        'type' => $friendlyType,
                    ];
                }
            }
        }

        return [
            'is_maintenance' => false,
            'type' => null,
        ];
    }

    /**
     * Triage a server spike or run a safe simulation. In watch/simulation mode, executes NO commands.
     *
     * @return array{ok: bool, run: ?AiRemedyRun, analysis: array<string, mixed>, telemetry: array<string, mixed>, error?: string}
     */
    public function triageServerSpike(Server $server, string $reason, string $actor = 'watch_mode', bool $isSimulation = false): array
    {
        if ($isSimulation) {
            return $this->runServerSpikeTriage($server, $reason, $actor, true);
        }

        return $this->withTriageClaim("server:{$server->id}", fn () => $this->runServerSpikeTriage($server, $reason, $actor, false))
            ?? [
                'ok' => false,
                'run' => null,
                'analysis' => [],
                'telemetry' => [],
                'error' => "Server {$server->name} is already being triaged.",
            ];
    }

    /**
     * @return array{ok: bool, run: ?AiRemedyRun, analysis: array<string, mixed>, telemetry: array<string, mixed>, error?: string}
     */
    protected function runServerSpikeTriage(Server $server, string $reason, string $actor, bool $isSimulation): array
    {
        if (! $isSimulation && $this->isServerInCooldown($server)) {
            return [
                'ok' => false,
                'run' => null,
                'analysis' => [],
                'telemetry' => [],
                'error' => "Server {$server->name} was recently triaged within the last {$this->getCooldownMinutes()} minutes (cooldown active).",
            ];
        }

        $mode = $this->getMode();

        if ($isSimulation) {
            $actor = 'simulation';
        } elseif ($actor === 'watch_mode') {
            $actor = match ($mode) {
                self::MODE_WATCH => 'watch_mode',
                self::MODE_INTERACTIVE => 'interactive',
                self::MODE_AUTO_HEAL => 'autonomous',
                default => 'watch_mode',
            };
        }

        // Step 1: Collect read-only SSH telemetry
        $telemetry = $this->collector->collect($server);
        if (! $telemetry['ok']) {
            return [
                'ok' => false,
                'run' => null,
                'analysis' => [],
                'telemetry' => $telemetry,
                'error' => $telemetry['error'] ?? 'Failed to collect server telemetry.',
            ];
        }

        // Log excerpts and process arguments can hold invalid UTF-8, which
        // json_encode (the prompt and the JSON columns) cannot represent.
        $telemetry = self::scrubUtf8($telemetry);

        // Step 2: OpenRouter AI Analysis
        $triggerReason = $isSimulation ? "[SIMULATION / WATCH MODE] {$reason}" : $reason;
        $telemetry['wordpress_sites'] = app(ServerSiteContext::class)->sites($server);

        $recentSpikesCount = AiRemedyRun::query()
            ->where('server_id', $server->id)
            ->where('started_at', '>=', now()->subHours(48))
            ->where('trigger_type', AiRemedyRun::TRIGGER_SERVER_SPIKE)
            ->count();
        $telemetry['recent_spikes_48h'] = $recentSpikesCount;

        $analysis = $this->client->diagnoseServerSpike($telemetry, $triggerReason);

        if ($recentSpikesCount >= 5 && ! str_contains($analysis['summary'] ?? '', 'Chronic Saturation')) {
            $analysis['summary'] = ($analysis['summary'] ?? '')." [Chronic Saturation Alert: {$recentSpikesCount} spikes in last 48h — recurring capacity pressure]";
        }

        // Step 3: Check for recognized benign maintenance activity
        $maintenance = $this->detectMaintenance($telemetry, $analysis);

        if ($maintenance['is_maintenance']) {
            $status = AiRemedyRun::STATUS_ALLOWED_MAINTENANCE;
            $mType = $maintenance['type'] ?: 'Allowed Maintenance';
            if (! str_contains($analysis['root_cause'], $mType)) {
                $analysis['root_cause'] = "{$mType}: {$analysis['root_cause']}";
            }
        } else {
            $status = $analysis['is_fixable'] ? AiRemedyRun::STATUS_ANALYZED : AiRemedyRun::STATUS_UNFIXABLE;
        }

        $safety = $this->guard->evaluateBatch($analysis['commands'] ?? []);
        $effectiveTier = $safety['highest_tier'];

        $run = $this->recordRun([
            'trigger_type' => AiRemedyRun::TRIGGER_SERVER_SPIKE,
            'status' => $status,
            'server_id' => $server->id,
            'actor' => $actor,
            'model_used' => $this->client->getModel(),
            'prompt_tokens' => $analysis['prompt_tokens'],
            'completion_tokens' => $analysis['completion_tokens'],
            'total_cost_usd' => $analysis['cost_usd'],
            'trigger_reason' => $triggerReason,
            'telemetry_snapshot' => $telemetry,
            'diagnosis_summary' => $analysis['summary'],
            'root_cause' => $analysis['root_cause'],
            'safety_tier' => $effectiveTier,
            'is_fixable' => (bool) ($analysis['is_fixable'] ?? true),
            'is_maintenance' => (bool) ($analysis['is_maintenance'] ?? false),
            'maintenance_type' => $analysis['maintenance_type'] ?? null,
            'proposed_commands' => $analysis['commands'],
            'before_metrics' => $telemetry,
            'started_at' => now(),
        ]);

        // Auto-heal only if explicitly set, not simulation, and verified Tier 1 Safe by backend guard
        if (! $isSimulation && $mode === self::MODE_AUTO_HEAL && $actor === 'autonomous' && $analysis['is_fixable'] && $effectiveTier === CommandSafetyGuard::TIER_1_SAFE && $safety['allowed'] && $this->policy->autoExecuteBlockedReason($run) === null && $this->currentMode() === self::MODE_AUTO_HEAL) {
            $this->executor->execute($run);
        } else {
            $autoMuteMaintenance = (bool) $this->settings->get('clockwork.ai_remedy.auto_mute_maintenance_alerts', true);
            $shouldNotify = ! ($maintenance['is_maintenance'] && $autoMuteMaintenance);

            if ($shouldNotify) {
                try {
                    if (app()->has(ChatNotifier::class)) {
                        app(ChatNotifier::class)->aiRemedyTriaged($run->fresh());
                    }
                } catch (Throwable $e) {
                    Log::warning('ai_remedy.triaged_notification_failed', [
                        'run_id' => $run->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                Log::info('ai_remedy.maintenance_spike_muted', [
                    'run_id' => $run->id,
                    'server_id' => $server->id,
                    'maintenance_type' => $maintenance['type'],
                ]);
            }
        }

        return [
            'ok' => true,
            'run' => $run->fresh(),
            'analysis' => $analysis,
            'telemetry' => $telemetry,
        ];
    }
}
