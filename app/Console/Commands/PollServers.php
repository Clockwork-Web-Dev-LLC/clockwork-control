<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\ServerMetric;
use App\Services\Chat\ChatNotifier;
use App\Services\CloudProvider\CloudProviderRegistry;
use App\Services\Monitoring\CpuStatusClassifier;
use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\AiRemedy\Services\AiRemedyTriager;
use Modules\Core\Contracts\CloudProvider;
use Modules\Core\Contracts\ReportsInstanceStates;
use Modules\Core\ModuleStateResolver;

#[Signature('clockwork:poll-servers')]
#[Description('Poll cloud-provider metrics (DigitalOcean, Hetzner, and Azure) for every linked server and update its health status (green/yellow/red).')]
class PollServers extends Command
{
    public function handle(
        CloudProviderRegistry $registry,
        CpuStatusClassifier $classifier,
        ?ChatNotifier $notifier = null
    ): int {
        $notifier ??= app()->has(ChatNotifier::class) ? app(ChatNotifier::class) : null;
        $providers = $registry->all();

        // We poll any server that has a provider_id (regardless of which
        // cloud). If no provider client is configured at all, there's
        // nothing to do — but a partial config is fine: each server uses
        // its own provider's adapter.
        if (array_filter($providers, fn (CloudProvider $p) => $p->isConfigured()) === []) {
            $this->error('No cloud provider tokens are configured. Set CLOCKWORK_DIGITALOCEAN_TOKEN, CLOCKWORK_HETZNER_TOKEN, and/or CLOCKWORK_AZURE_* credentials.');

            return self::FAILURE;
        }

        $windowMinutes = (int) config('clockwork.monitoring.metrics_window_minutes', 15);
        $now = Carbon::now();
        $end = $now->getTimestamp();
        $start = $end - ($windowMinutes * 60);

        $linked = Server::query()
            ->whereNotNull('provider_id')
            ->where('is_ignored', false)
            ->get();
        $unlinked = Server::query()
            ->whereNull('provider_id')
            ->where('is_ignored', false)
            ->count();
        $ignored = Server::query()->where('is_ignored', true)->count();

        $this->info(sprintf(
            'Polling %d linked server(s) over the last %d min%s%s',
            $linked->count(),
            $windowMinutes,
            $unlinked ? " ({$unlinked} unlinked → unknown)" : '',
            $ignored ? " ({$ignored} ignored, skipped)" : '',
        ));

        // One list call per provider beats N existence checks. We use these
        // to detect droplets/servers deleted at the provider — DO's metrics
        // endpoint keeps returning zero-valued samples for ~10-30 min after
        // destruction, so without this check a deleted droplet keeps showing
        // green until someone notices. Null = "couldn't fetch live list (or
        // this provider doesn't support the check, e.g. Azure), can't judge
        // deletion this run" — we skip the deletion check rather than
        // mass-flag everything as gone.
        // Providers that report instance state (running / off / suspended /
        // locked) answer the alive-ids question from the same listing.
        $aliveIdsByProvider = [];
        $statesByProvider = [];
        foreach ($providers as $provider) {
            if ($provider instanceof ReportsInstanceStates) {
                $states = $provider->instanceStates();
                $statesByProvider[$provider->id()] = $states;
                $aliveIdsByProvider[$provider->id()] = $states === null ? null : array_map('strval', array_keys($states));

                continue;
            }
            $aliveIdsByProvider[$provider->id()] = $provider->aliveProviderIds();
        }

        $stats = [
            Server::STATUS_GREEN => 0,
            Server::STATUS_YELLOW => 0,
            Server::STATUS_RED => 0,
            Server::STATUS_UNKNOWN => 0,
            'errors' => 0,
            'deleted' => 0,
            'not_running' => 0,
        ];

        foreach ($linked as $server) {
            $provider = $registry->resolve($server->provider);
            // Null when $provider is NullCloudProvider (its id() isn't in
            // $aliveIdsByProvider, which is only seeded from $registry->all())
            // — same "can't judge deletion this run" meaning as a provider
            // whose own aliveProviderIds() call failed.
            $aliveIds = $aliveIdsByProvider[$provider->id()] ?? null;

            if ($provider->isDeletedAtProvider($server, $aliveIds)) {
                $server->status = Server::STATUS_UNKNOWN;
                $server->last_polled_at = $now;
                $server->provider_missing_since ??= $now;
                $server->save();
                $stats['deleted']++;
                $stats[Server::STATUS_UNKNOWN]++;
                $this->warn(sprintf(
                    '  ✗ %s [%s]: provider_id %s not found at %s — deleted? status=unknown',
                    $server->name,
                    $server->provider,
                    $server->provider_id,
                    $server->provider,
                ));

                continue;
            }

            $state = $statesByProvider[$provider->id()][(string) $server->provider_id] ?? null;
            if ($state !== null && $this->handleInstanceState($server, $state, $now, $notifier)) {
                $stats['not_running']++;
                $stats[Server::STATUS_UNKNOWN]++;

                continue;
            }

            try {
                $sample = $provider->metrics($server, $start, $end);
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->warn("  ✗ {$server->name}: {$e->getMessage()}");

                continue;
            }

            $status = $classifier->statusForCpu($sample['cpu_pct']);

            $previous = $server->status;
            $server->status = $status;
            $server->last_polled_at = $now;
            $server->provider_missing_since = null;

            if ($status === Server::STATUS_RED && $previous !== Server::STATUS_RED) {
                $server->last_alert_at = $now;
                $this->triggerAiRemedySpike($server, $sample['cpu_pct']);
                $notifier?->serverWentRed($server, $sample['cpu_pct'], "Cloud metrics reported CPU spike to {$sample['cpu_pct']}% (status: RED)");
            } elseif ($status === Server::STATUS_GREEN && $previous === Server::STATUS_RED) {
                $notifier?->serverRecovered($server);
            }

            $server->save();
            $stats[$status]++;

            ServerMetric::create([
                'server_id' => $server->id,
                'recorded_at' => $now,
                'cpu_pct' => $sample['cpu_pct'],
                'memory_pct' => $sample['memory_pct'],
                'disk_pct' => $sample['disk_pct'],
                'load_1' => $sample['load_1'],
            ]);

            $this->line(sprintf(
                '  %s %s [%s]: cpu %s mem %s disk %s load1 %s → %s',
                $this->statusGlyph($status),
                $server->name,
                $server->provider,
                $sample['cpu_pct'] === null ? '—' : number_format($sample['cpu_pct'], 1).'%',
                $sample['memory_pct'] === null ? '—' : number_format($sample['memory_pct'], 1).'%',
                $sample['disk_pct'] === null ? '—' : number_format($sample['disk_pct'], 1).'%',
                $sample['load_1'] === null ? '—' : number_format($sample['load_1'], 2),
                $status,
            ));
        }

        $this->newLine();
        $this->info(sprintf(
            'Done. green=%d yellow=%d red=%d unknown=%d errors=%d deleted=%d not_running=%d',
            $stats[Server::STATUS_GREEN],
            $stats[Server::STATUS_YELLOW],
            $stats[Server::STATUS_RED],
            $stats[Server::STATUS_UNKNOWN],
            $stats['errors'],
            $stats['deleted'],
            $stats['not_running'],
        ));

        return self::SUCCESS;
    }

    /**
     * Act on the provider-reported state of a server's instance. Returns true
     * when the instance is not running (off, suspended, locked): the server is
     * marked unknown, metrics are skipped, and the team is told once per
     * change of state. A running instance clears a previously recorded state
     * with a recovery message. Transitional states (booting, resizing) change
     * nothing.
     */
    protected function handleInstanceState(Server $server, string $state, Carbon $now, ?ChatNotifier $notifier): bool
    {
        $previous = $server->provider_state;

        if (in_array($state, ReportsInstanceStates::ALERT_STATES, true)) {
            $server->status = Server::STATUS_UNKNOWN;
            $server->last_polled_at = $now;
            $server->provider_missing_since = null;
            $server->provider_state = $state;
            $server->save();

            $this->warn("  ✗ {$server->name} [{$server->provider}]: instance {$server->provider_id} is {$state} at the provider — status=unknown");

            if ($previous !== $state) {
                $hint = $state === ReportsInstanceStates::STATE_SUSPENDED
                    ? ' Suspensions are usually billing-related: check the provider account.'
                    : '';
                $this->notify($notifier, "🛑 Server **{$server->name}** ({$server->provider} {$server->provider_id}) is **{$state}** at the provider. Its sites are likely down.{$hint}");
                Log::warning('poll_servers.instance_not_running', ['server_id' => $server->id, 'state' => $state]);
            }

            return true;
        }

        if ($state === ReportsInstanceStates::STATE_RUNNING && $previous !== null) {
            $server->provider_state = null;
            $server->save();
            $this->notify($notifier, "✅ Server **{$server->name}** ({$server->provider} {$server->provider_id}) is running again at the provider (was {$previous}).");
        }

        return false;
    }

    private function notify(?ChatNotifier $notifier, string $message): void
    {
        try {
            $notifier?->send($message);
        } catch (\Throwable $e) {
            Log::warning('poll_servers.notify_failed', ['error' => $e->getMessage()]);
        }
    }

    protected function statusGlyph(string $status): string
    {
        return match ($status) {
            Server::STATUS_GREEN => '✓',
            Server::STATUS_YELLOW => '!',
            Server::STATUS_RED => '✗',
            default => '?',
        };
    }

    /**
     * Trigger AiRemedy spike triage when a server status transitions to RED.
     */
    protected function triggerAiRemedySpike(Server $server, ?float $cpuPct): void
    {
        if (! class_exists(AiRemedyTriager::class)) {
            return;
        }

        try {
            $resolver = app(ModuleStateResolver::class);
            if (! $resolver->isEnabled('ai-remedy')) {
                return;
            }

            $settings = app(Settings::class);
            if (! (bool) $settings->get('clockwork.ai_remedy.auto_triage_spikes', true)) {
                return;
            }

            $triager = app(AiRemedyTriager::class);
            if ($triager->isServerInCooldown($server)) {
                return;
            }

            $formattedCpu = $cpuPct !== null ? round($cpuPct, 1).'%' : 'high';
            $triager->triageServerSpike(
                server: $server,
                reason: "Cloud metrics reported CPU spike to {$formattedCpu} (Status: RED)",
            );
        } catch (\Throwable $e) {
            Log::warning('poll_servers.ai_remedy_spike_failed', [
                'server_id' => $server->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
