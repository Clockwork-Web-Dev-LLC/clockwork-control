<?php

namespace Modules\AiRemedy\Services;

use App\Models\Server;
use App\Models\User;
use App\Services\ActionLog\ActionLogger;
use App\Services\Chat\ChatNotifier;
use App\Services\Ssh\SshClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\AiRemedy\Models\AiRemedyRun;
use phpseclib3\Net\SSH2;
use Throwable;

class RemedyExecutor
{
    public function __construct(
        protected SshClient $ssh,
        protected CommandSafetyGuard $guard,
        protected ServerTelemetryCollector $collector,
        protected ActionLogger $actionLogger,
        protected RunApprovalPolicy $policy,
        protected SpinupWpServiceRoute $spinupWp,
    ) {}

    /**
     * Execute approved remediation commands on the target server.
     *
     * @param  array<int, string>|null  $customCommands  Optional override of run's proposed commands (e.g. an operator-selected subset)
     * @param  list<array<string, mixed>>  $decisions  Per-proposed-command operator decisions (run / edited / skipped) for the audit trail
     * @return array{ok: bool, output: string, run: AiRemedyRun, error?: string, conflict?: bool}
     */
    public function execute(AiRemedyRun $run, ?array $customCommands = null, array $decisions = [], ?User $approvedBy = null): array
    {
        $blocked = $this->policy->blockedReason($run);
        if ($blocked !== null) {
            return ['ok' => false, 'output' => '', 'run' => $run, 'error' => $blocked, 'conflict' => true];
        }

        $server = $run->server;
        if (! $server) {
            $run->update([
                'status' => AiRemedyRun::STATUS_FAILED,
                'error_message' => 'No server associated with this remedy run.',
            ]);

            return ['ok' => false, 'output' => '', 'run' => $run, 'error' => 'No server found.'];
        }

        $commandsToRun = array_values($customCommands ?: $run->proposed_commands ?: []);
        if (empty($commandsToRun)) {
            return ['ok' => false, 'output' => '', 'run' => $run, 'error' => 'No commands to execute.'];
        }

        foreach ($commandsToRun as $cmd) {
            if (! is_string($cmd) || trim($cmd) === '') {
                return ['ok' => false, 'output' => '', 'run' => $run, 'error' => 'Blank commands cannot be executed.'];
            }
        }

        // Normalize common command variations/hallucinations (e.g. per-site PHP-FPM service units)
        $commandsToRun = array_map([$this, 'normalizeCommand'], $commandsToRun);

        // Safety policy check
        $safety = $this->guard->evaluateBatch($commandsToRun);
        if (! $safety['allowed']) {
            $errMsg = 'Blocked by Safety Policy: '.implode('; ', $safety['rejected_commands']);
            $run->update([
                'status' => AiRemedyRun::STATUS_REJECTED,
                'error_message' => $errMsg,
            ]);

            return ['ok' => false, 'output' => '', 'run' => $run, 'error' => $errMsg];
        }

        // Auto-Heal acting on its own may only run Tier 1. Once an admin has
        // reviewed and approved the run, it is a human decision like any
        // Copilot run, so these autonomous-only gates no longer apply.
        $unattended = $run->actor === 'autonomous' && $approvedBy === null;

        if ($unattended && $safety['highest_tier'] !== CommandSafetyGuard::TIER_1_SAFE) {
            $errMsg = 'Autonomous execution blocked: commands require manual review (not Tier 1 safe).';
            $run->update([
                'status' => AiRemedyRun::STATUS_REJECTED,
                'error_message' => $errMsg,
            ]);

            return ['ok' => false, 'output' => '', 'run' => $run, 'error' => $errMsg];
        }

        // Autonomous runs also get the review panel's per-command checks (e.g.
        // a wp-cli/.maintenance command aimed at a guessed site path). Leave
        // the run reviewable rather than rejected so an operator can apply
        // the panel's suggested correction.
        if ($unattended && ($reason = $this->policy->autoExecuteBlockedReason($run, $commandsToRun)) !== null) {
            $run->update(['error_message' => 'Autonomous execution held for review: '.$reason]);

            return ['ok' => false, 'output' => '', 'run' => $run, 'error' => $reason];
        }

        // Enforce site-path and site-user pairing for every execution path
        // (including direct PHP callers), not just the HTTP review UI.
        $siteContext = app(ServerSiteContext::class);
        foreach ($commandsToRun as $cmd) {
            if (($siteProblem = $siteContext->problem($cmd, $server)) !== null) {
                return ['ok' => false, 'output' => '', 'run' => $run, 'error' => $siteProblem];
            }
            if (($pidProblem = $this->policy->pidProblem($cmd, $run)) !== null) {
                return ['ok' => false, 'output' => '', 'run' => $run, 'error' => $pidProblem];
            }
        }

        // One execution per server at a time: two fixes racing on the same box
        // (or a double-click) must never interleave SSH commands.
        $lock = Cache::lock("ai-remedy:execute:server:{$server->id}", 300);
        if (! $lock->get()) {
            return ['ok' => false, 'output' => '', 'run' => $run, 'error' => 'Another AiRemedy fix is already running on this server.', 'conflict' => true];
        }

        try {
            // Atomically claim the run so it can only ever execute once, even if
            // two requests pass the policy check at the same moment.
            $claimed = AiRemedyRun::query()
                ->whereKey($run->id)
                ->whereIn('status', RunApprovalPolicy::EXECUTABLE_STATUSES)
                ->update([
                    'status' => AiRemedyRun::STATUS_EXECUTING,
                    'approved_commands' => $commandsToRun,
                ]);

            if ($claimed === 0) {
                return ['ok' => false, 'output' => '', 'run' => $run->fresh() ?? $run, 'error' => 'This fix is already running or has already been run.', 'conflict' => true];
            }

            $run->refresh();

            return $this->runCommands($run, $server, $commandsToRun, $decisions, $approvedBy);
        } finally {
            $lock->release();
        }
    }

    /**
     * SSH users on most fleet servers need a password for sudo. A `sudo ...`
     * command runs through SshClient::runPrivileged(), which hands the stored
     * password to the remote shell on stdin (never on the command line, where
     * every local user could read it from /proc), using plain sudo when the
     * user has NOPASSWD. Anything else runs as-is.
     *
     * Embedding $cmd in the script is safe: CommandSafetyGuard has already
     * rejected shell metacharacters (; & | ` $ > < ( ) and newlines).
     */
    protected function runOnSession(SSH2 $session, string $cmd, Server $server): string
    {
        $cmd = trim($cmd);
        if (! str_starts_with($cmd, 'sudo ') || empty($server->ssh_password)) {
            return (string) $session->exec($cmd);
        }

        $args = substr($cmd, strlen('sudo '));
        $script = 'if sudo -n true 2>/dev/null; then sudo '.$args.'; '
            .'else printf \'%s\\n\' "$CW_SUDO_PW" | sudo -S -p \'\' '.$args.'; fi';

        return SshClient::runPrivileged($session, $server->ssh_password, $script, 30);
    }

    private function redactSudoPassword(string $output, Server $server): string
    {
        return empty($server->ssh_password) ? $output : str_replace((string) $server->ssh_password, '[redacted]', $output);
    }

    /**
     * @param  list<string>  $commandsToRun
     * @param  list<array<string, mixed>>  $decisions
     * @return array{ok: bool, output: string, run: AiRemedyRun, results: list<array<string, mixed>>, error?: string}
     */
    protected function runCommands(AiRemedyRun $run, Server $server, array $commandsToRun, array $decisions, ?User $approvedBy): array
    {
        $start = microtime(true);
        $fullOutput = '';
        $hadError = false;
        $errorMessage = null;
        $results = [];

        $session = null;

        try {
            foreach ($commandsToRun as $cmd) {
                $fullOutput .= "$ {$cmd}\n";

                if ($this->spinupWp->applies($cmd, $server)) {
                    // Service restarts on SpinupWP servers go through the API: no sudo needed.
                    $apiResult = $this->spinupWp->run($cmd, $server);
                    $cmdOutput = $apiResult['output'];
                    $exitStatus = $apiResult['exit_status'];
                    $route = 'spinupwp_api';
                } else {
                    // Connect lazily so an all-API fix never needs SSH at all.
                    if ($session === null) {
                        $session = $this->ssh->connect($server);
                        $session->setTimeout(30);
                    }

                    $cmdOutput = $this->runOnSession($session, $cmd, $server);
                    $route = 'ssh';

                    // A command cut off by the timeout has no exit status of
                    // its own: phpseclib keeps whatever the previous command
                    // on this session reported (often 0), so reading it would
                    // record an unfinished fix as a success. Treat it as a
                    // failure and stop; the channel may still be busy anyway.
                    if ($session->isTimeout()) {
                        $results[] = [
                            'command' => $cmd,
                            'route' => $route,
                            'exit_status' => null,
                            'timed_out' => true,
                            'output' => Str::limit($this->redactSudoPassword($cmdOutput, $server), 2000),
                        ];
                        $fullOutput .= $this->redactSudoPassword($cmdOutput, $server)."\n[Command timed out before it finished]\n";
                        $hadError = true;
                        $errorMessage = "Command '{$cmd}' timed out before it finished; its exit status is unknown.";
                        break;
                    }

                    $exitStatus = 0;
                    try {
                        $status = $session->getExitStatus();
                        $exitStatus = ($status !== false && $status !== null) ? (int) $status : 0;
                    } catch (\BadMethodCallException) {
                        $exitStatus = 0;
                    }
                }

                // Defense in depth: never persist or display the sudo password,
                // even if a command's output somehow echoes it back.
                $cmdOutput = $this->redactSudoPassword($cmdOutput, $server);

                $fullOutput .= $cmdOutput."\n";

                $results[] = [
                    'command' => $cmd,
                    'route' => $route,
                    'exit_status' => $exitStatus,
                    'output' => Str::limit($cmdOutput, 2000),
                ];

                if ($exitStatus !== 0) {
                    // If a kill/renice/ionice command targeted a PID that already terminated naturally,
                    // treat it as non-fatal so remaining commands (e.g. cache flush, service reload) proceed.
                    if ($this->isProcessAlreadyTerminated($cmd, $cmdOutput, $exitStatus)) {
                        $fullOutput .= "[Notice: target process already terminated naturally — proceeding]\n";
                        Log::info('ai_remedy.process_already_terminated', [
                            'server_id' => $server->id,
                            'command' => $cmd,
                            'output' => trim($cmdOutput),
                        ]);
                    } else {
                        $hadError = true;
                        $errorMessage = "Command '{$cmd}' exited with non-zero status code {$exitStatus}.";
                        $fullOutput .= "[Process exited with code {$exitStatus}]\n";
                        break;
                    }
                }
            }

            $session?->disconnect();
        } catch (Throwable $e) {
            $hadError = true;
            $errorMessage = $e->getMessage();
            $fullOutput .= "\n[Execution Exception]: ".$e->getMessage();
        }

        // Commands after a failure never ran; record that explicitly.
        foreach (array_slice($commandsToRun, count($results)) as $notRun) {
            $results[] = ['command' => $notRun, 'exit_status' => null, 'output' => null, 'not_run' => true];
        }

        $elapsedMs = (int) round((microtime(true) - $start) * 1000);

        // Gather post-remedy telemetry
        $afterTelemetry = $this->collector->collect($server);

        $isOk = ! $hadError;
        $status = $isOk ? AiRemedyRun::STATUS_RESOLVED : AiRemedyRun::STATUS_FAILED;

        $run->update([
            'status' => $status,
            'execution_output' => $fullOutput,
            'after_metrics' => $afterTelemetry['ok'] ? $afterTelemetry : null,
            'completed_at' => Carbon::now(),
            'error_message' => $hadError ? ($errorMessage ?? 'SSH execution failed.') : null,
        ]);

        // Record in Clockwork ActionLogger
        $this->actionLogger->record(
            actionType: 'ai_remediation',
            summary: "AiRemedy executed on {$server->name}: {$run->summary_safe()}",
            server: $server,
            target: $run->status,
            details: [
                'run_id' => $run->id,
                'model' => $run->model_used,
                'commands' => $commandsToRun,
                'decisions' => $decisions,
                'results' => $results,
                'approved_by_user_id' => $approvedBy?->id,
                'cost_usd' => $run->total_cost_usd,
            ],
            ok: $isOk,
            elapsedMs: $elapsedMs,
            actor: $run->actor,
        );

        // Notify chat channels (Slack, Mattermost)
        try {
            if (app()->has(ChatNotifier::class)) {
                app(ChatNotifier::class)->aiRemedyExecuted($run->fresh());
            }
        } catch (Throwable $e) {
            Log::warning('ai_remedy.notification_failed', [
                'run_id' => $run->id,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'ok' => $isOk,
            'output' => $fullOutput,
            'run' => $run->fresh() ?? $run,
            'results' => $results,
        ];
    }

    /**
     * Normalize common command variations/hallucinations (e.g. per-site PHP-FPM service units).
     */
    public function normalizeCommand(string $cmd): string
    {
        $cmd = trim($cmd);

        // Normalize hallucinated per-site PHP-FPM units:
        // 'sudo systemctl reload php8.3-fpm-sitename.service' -> 'sudo systemctl reload php8.3-fpm'
        if (preg_match('/^(sudo\s+systemctl\s+(?:reload|restart|status))\s+php([0-9\.]+)-fpm-[a-zA-Z0-9_\-]+(?:\.service)?$/i', $cmd, $m)) {
            return "{$m[1]} php{$m[2]}-fpm";
        }

        if (preg_match('/^(sudo\s+service)\s+php([0-9\.]+)-fpm-[a-zA-Z0-9_\-]+\s+(reload|restart|status)$/i', $cmd, $m)) {
            return "{$m[1]} php{$m[2]}-fpm {$m[3]}";
        }

        return $cmd;
    }

    /**
     * Determine if a command failed specifically because the target process had already exited.
     */
    protected function isProcessAlreadyTerminated(string $cmd, string $output, int $exitStatus): bool
    {
        if ($exitStatus !== 1) {
            return false;
        }

        if (! preg_match('/^sudo\s+(kill|pkill|renice|ionice)\b/i', $cmd)) {
            return false;
        }

        return (bool) preg_match('/no such process/i', $output);
    }
}
