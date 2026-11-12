<?php

namespace Modules\AiRemedy\Services;

use App\Models\User;
use Modules\AiRemedy\Models\AiRemedyRun;

/**
 * Decides whether an operator may approve and run a run's proposed fix, and
 * classifies each proposed command so the review panel can offer per-command
 * choices. Shared by the execute endpoint, RemedyExecutor, and the views so the
 * UI never offers a Run button the backend would refuse.
 */
class RunApprovalPolicy
{
    /**
     * Diagnoses older than this are refused; the server has likely changed
     * since the telemetry was taken, so the operator re-diagnoses instead.
     */
    public const MAX_AGE_MINUTES = 120;

    /**
     * Core daemons whose process must never be signalled or reprioritised by
     * PID: killing one takes every site on the server down (or locks us out).
     * Restart or reload the service instead.
     */
    public const PROTECTED_PROCESS_PATTERN = '/^(?:\S*\/)?(?:systemd|init|sshd|mysqld|mysqld_safe|mariadbd|containerd|dockerd|redis-server|memcached|fail2ban-server)\b|^sshd:|nginx: master|php-fpm: master/i';

    /** Statuses a run can be executed from. */
    public const EXECUTABLE_STATUSES = [
        AiRemedyRun::STATUS_PENDING,
        AiRemedyRun::STATUS_ANALYZED,
        AiRemedyRun::STATUS_ALLOWED_MAINTENANCE,
    ];

    public function __construct(
        protected CommandSafetyGuard $guard,
        protected SpinupWpServiceRoute $spinupWp,
        protected ServerSiteContext $sites,
    ) {}

    /**
     * Why this run can't be executed, or null when it can.
     */
    public function blockedReason(AiRemedyRun $run): ?string
    {
        if ($run->isSimulation()) {
            return 'Simulations never execute commands.';
        }

        if ($run->isWatchMode()) {
            return 'Recorded in Shadow (Watch) Mode, which never executes commands. Switch to Copilot mode or run Diagnose on the server to act on it.';
        }

        if (! in_array($run->status, self::EXECUTABLE_STATUSES, true)) {
            return match ($run->status) {
                AiRemedyRun::STATUS_EXECUTING => 'This fix is already running.',
                AiRemedyRun::STATUS_RESOLVED, AiRemedyRun::STATUS_FAILED => 'This fix has already been run. Diagnose the server again to get a fresh fix.',
                AiRemedyRun::STATUS_UNFIXABLE => 'AiRemedy marked this incident as needing a developer; there is no fix to run.',
                AiRemedyRun::STATUS_REJECTED => 'This fix was rejected by the safety policy.',
                default => "Runs with status \"{$run->status}\" can't be executed.",
            };
        }

        if (! $run->server_id) {
            return 'No server is linked to this incident, so there is nowhere to run the fix.';
        }

        if (empty($run->proposed_commands)) {
            return 'AiRemedy did not propose any commands.';
        }

        $startedAt = $run->started_at ?? $run->created_at;
        if ($startedAt && $startedAt->lt(now()->subMinutes(self::MAX_AGE_MINUTES))) {
            return 'This diagnosis is more than '.(self::MAX_AGE_MINUTES / 60).' hours old. Diagnose the server again before running a fix.';
        }

        return null;
    }

    /**
     * Why this run can't execute without a human reviewing it first, or null
     * when Auto-Heal may run it. Stricter than blockedReason(): every command
     * must be Tier 1 AND pass the same per-command checks the review panel
     * applies (including targeting a real site on the server), since nobody
     * sees an autonomous run's commands before they execute.
     */
    /**
     * @param  list<string>|null  $commands  The commands about to run, when they differ from the proposal
     */
    public function autoExecuteBlockedReason(AiRemedyRun $run, ?array $commands = null): ?string
    {
        if ($run->actor !== 'autonomous') {
            return 'Only Autonomous Self-Healing runs execute without review.';
        }

        $review = $this->review($run, null, $commands);
        if (! $review['executable']) {
            return $review['blocked_reason'];
        }

        foreach ($review['commands'] as $command) {
            if (! $command['allowed']) {
                return "Needs review: `{$command['command']}`: {$command['reason']}";
            }

            if ($command['tier'] !== CommandSafetyGuard::TIER_1_SAFE) {
                return "Needs review: `{$command['command']}` is not Tier 1.";
            }
        }

        return null;
    }

    /**
     * Why a kill / renice / ionice command must not run for this run, or null
     * when it may (or doesn't target PIDs). The model writes the PIDs, so each
     * one must be a process the telemetry for this run actually captured, must
     * not be a core daemon, and the diagnosis must be recent enough that the
     * PID hasn't plausibly exited and been reused by something else.
     */
    public function pidProblem(string $command, AiRemedyRun $run): ?string
    {
        $pids = CommandSafetyGuard::targetPids($command);
        if ($pids === null) {
            return null;
        }

        if ($pids === []) {
            return 'Process commands must name at least one PID.';
        }

        $maxAge = max(1, (int) config('clockwork.ai_remedy.pid_command_max_age_minutes', 10));
        $takenAt = $run->started_at ?? $run->created_at;
        if (! $takenAt || $takenAt->lt(now()->subMinutes($maxAge))) {
            return "Process IDs in this diagnosis are more than {$maxAge} minutes old and may now belong to a different process. Diagnose the server again.";
        }

        $known = [];
        $telemetry = $run->telemetry_snapshot ?? [];
        foreach (['top_cpu', 'top_mem'] as $list) {
            foreach ((array) ($telemetry[$list] ?? []) as $proc) {
                if (is_array($proc) && isset($proc['pid']) && ctype_digit((string) $proc['pid'])) {
                    $known[(int) $proc['pid']] = (string) ($proc['command'] ?? '');
                }
            }
        }

        foreach ($pids as $pid) {
            if ($pid <= 1) {
                return "PID {$pid} is never a valid target.";
            }
            if (! array_key_exists($pid, $known)) {
                return "PID {$pid} isn't one of the processes captured in this run's telemetry.";
            }
            if (preg_match(self::PROTECTED_PROCESS_PATTERN, trim($known[$pid]))) {
                return "PID {$pid} is a core service process ({$known[$pid]}); restart or reload the service instead.";
            }
        }

        return null;
    }

    /**
     * Review payload for the approval panel.
     *
     * @return array{
     *     executable: bool,
     *     can_execute: bool,
     *     blocked_reason: ?string,
     *     commands: list<array{index: int, command: string, tier: string, allowed: bool, reason: ?string, route: string, suggestion: ?string}>
     * }
     */
    /**
     * @param  list<string>|null  $toRun  Classify these instead of the proposed commands
     */
    public function review(AiRemedyRun $run, ?User $user = null, ?array $toRun = null): array
    {
        $blocked = $this->blockedReason($run);

        $server = $run->server;
        $commands = [];
        foreach (array_values($toRun ?? $run->proposed_commands ?? []) as $index => $command) {
            $command = (string) $command;
            $result = $this->guard->evaluate($command);
            $allowed = $result['allowed'];
            $reason = $result['reason'] ?? null;
            $suggestion = null;

            // The guard only checks command shape; make sure site commands
            // target a real site on this server (the LLM can guess paths).
            if ($allowed && $server && ($problem = $this->sites->problem($command, $server)) !== null) {
                $allowed = false;
                $reason = $problem;
                $suggestion = $this->sites->suggestion($command, $server);
            }

            if ($allowed && ($problem = $this->pidProblem($command, $run)) !== null) {
                $allowed = false;
                $reason = $problem;
            }

            $commands[] = [
                'index' => $index,
                'command' => $command,
                'tier' => $result['tier'],
                'allowed' => $allowed,
                'reason' => $reason,
                'route' => $server && $this->spinupWp->applies($command, $server) ? 'spinupwp_api' : 'ssh',
                'suggestion' => $suggestion,
            ];
        }

        return [
            'executable' => $blocked === null,
            // Execution is admin-only (see routes/web.php); operators can see the
            // panel's classification but not the Run button.
            'can_execute' => $blocked === null && (bool) $user?->isAdmin(),
            'blocked_reason' => $blocked,
            'commands' => $commands,
        ];
    }
}
