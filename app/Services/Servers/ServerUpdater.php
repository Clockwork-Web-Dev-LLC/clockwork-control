<?php

namespace App\Services\Servers;

use App\Models\Server;
use App\Services\Ssh\SshClient;

/**
 * Run `apt-get update && upgrade && autoremove` over SSH, optionally schedule a reboot.
 *
 * Mirrors the Fail2banProvisioner pattern: a self-contained bash script run through
 * SshClient::runPrivileged(), which supplies the sudo password on stdin so it never
 * appears on the command line or inside heredocs.
 *
 * Long-running by design — apt-get upgrade can take 1–3 minutes depending on the package
 * set. Caller should run this off the request path (e.g. via clockwork:process-server-updates).
 */
class ServerUpdater
{
    /**
     * A reboot time of day, 00:00 to 23:59. Anything looser (99:99) would
     * reach shutdown(8) on the server and fail there, after the updates ran.
     */
    public const REBOOT_TIME_PATTERN = '/^([01]?\d|2[0-3]):[0-5]\d$/';

    public function __construct(protected SshClient $ssh) {}

    /**
     * @return array{
     *     ok: bool,
     *     output: string,
     *     reboot_required_after: bool,
     *     reboot_scheduled: bool,
     *     nginx_state_after: string,
     *     message: string,
     * }
     */
    public function update(Server $server, ?string $rebootAtHHMM = null, bool $alwaysReboot = false): array
    {
        try {
            $session = $this->ssh->connect($server);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'output' => '',
                'reboot_required_after' => false,
                'reboot_scheduled' => false,
                'nginx_state_after' => 'unknown',
                'message' => 'SSH connect failed: '.$e->getMessage(),
            ];
        }

        $rebootArg = '';
        if ($rebootAtHHMM !== null && preg_match(self::REBOOT_TIME_PATTERN, $rebootAtHHMM)) {
            $rebootArg = $rebootAtHHMM;
        }

        // apt runs detached on the server (see buildStartScript): an upgrade
        // can legitimately take 5-30 minutes, and dpkg must never be killed
        // because an SSH channel timed out or dropped. This call only starts
        // it; the log is collected by polling below.
        $job = bin2hex(random_bytes(8));
        try {
            $start = SshClient::runPrivileged($session, $server->ssh_password, $this->buildStartScript($job, $rebootArg, $alwaysReboot), 60);
        } catch (\Throwable $e) {
            $start = 'start failed: '.$e->getMessage();
        } finally {
            $session->disconnect();
        }

        if (! str_contains($start, 'UPDATE_STARTED')) {
            return [
                'ok' => false,
                'output' => $start,
                'reboot_required_after' => false,
                'reboot_scheduled' => false,
                'nginx_state_after' => 'unknown',
                'message' => 'Update could not be started. See log for details.',
            ];
        }

        $output = $this->waitForJob($server, $job);
        if ($output === null) {
            $minutes = $this->maxMinutes();

            return [
                'ok' => false,
                'output' => $start."\n[clockwork-update] still running after {$minutes} minutes; job {$job} was left to finish on the server (log in /var/tmp/clockwork-update-{$job}/log).",
                'reboot_required_after' => false,
                'reboot_scheduled' => false,
                'nginx_state_after' => 'unknown',
                'message' => "Update did not finish within {$minutes} minutes; it is still running on the server. Check the server before queueing another.",
            ];
        }

        $aptOk = str_contains($output, 'STATUS: update-complete');
        $rebootRequiredAfter = str_contains($output, 'REBOOT_REQUIRED: yes');
        $rebootScheduled = str_contains($output, 'REBOOT_SCHEDULED: yes');

        // NGINX_POST_UPGRADE sentinel surfaces whether nginx survived the upgrade.
        // The nginx postinst can swallow start failures on major-version jumps
        // (e.g. 1.28 → 1.30), so apt-success ≠ nginx-running. We treat a failed
        // post-upgrade nginx state as a hard failure even when apt itself succeeded.
        $nginxState = match (true) {
            str_contains($output, 'NGINX_POST_UPGRADE: active') => 'active',
            str_contains($output, 'NGINX_POST_UPGRADE: recovered') => 'recovered',
            str_contains($output, 'NGINX_POST_UPGRADE: failed') => 'failed',
            str_contains($output, 'NGINX_POST_UPGRADE: absent') => 'absent',
            default => 'unknown',
        };

        $ok = $aptOk && $nginxState !== 'failed';

        $message = match (true) {
            ! $aptOk => 'Update failed. See log for details.',
            $nginxState === 'failed' => 'Update completed but nginx is not running. See log for details.',
            $nginxState === 'recovered' => 'Update complete (nginx had to be restarted after the upgrade).',
            $rebootScheduled => "Update complete. Reboot scheduled for {$rebootArg} server-local time.",
            $rebootRequiredAfter => 'Update complete. Reboot still pending.',
            default => 'Update complete.',
        };

        return [
            'ok' => $ok,
            'output' => $output,
            'reboot_required_after' => $rebootRequiredAfter,
            'reboot_scheduled' => $rebootScheduled,
            'nginx_state_after' => $nginxState,
            'message' => $message,
        ];
    }

    /**
     * Poll the detached job until its status file appears, for at most
     * clockwork.ssh.update_max_minutes. Returns the job's log, or null when
     * it is still running at the deadline. A failed poll (network blip) is
     * retried on the next tick; the job itself is unaffected.
     */
    protected function waitForJob(Server $server, string $job): ?string
    {
        $deadline = microtime(true) + $this->maxMinutes() * 60;
        $poll = max(0, (int) config('clockwork.ssh.update_poll_seconds', 15));

        do {
            if ($poll > 0) {
                sleep($poll);
            }

            try {
                $out = $this->ssh->execPrivileged($server, $this->buildPollScript($job), 60);
            } catch (\Throwable) {
                continue;
            }

            $marker = "UPDATE_DONE\n";
            $at = strpos($out, $marker);
            if ($at !== false) {
                return substr($out, $at + strlen($marker));
            }
            if (str_contains($out, 'UPDATE_MISSING')) {
                return "[clockwork-update] job {$job} disappeared from the server before it reported a result (rebooted?).";
            }
        } while (microtime(true) < $deadline);

        return null;
    }

    protected function maxMinutes(): int
    {
        return max(1, (int) config('clockwork.ssh.update_max_minutes', 45));
    }

    /**
     * Runs as the SSH user: stages the root-owned runner in a private
     * directory and launches it detached (a transient systemd unit where
     * available, otherwise setsid + nohup), so closing the SSH channel can't
     * kill dpkg. The sudo password is only needed here, to launch it.
     */
    protected function buildStartScript(string $job, string $rebootAt, bool $alwaysReboot): string
    {
        $runner = base64_encode($this->buildRunnerScript());

        return sprintf(<<<'BASH'
        set -e
        JOB=%s
        DIR=/var/tmp/clockwork-update-$JOB
        if sudo -n true 2>/dev/null; then
            do_sudo() { sudo "$@"; }
        else
            do_sudo() { printf '%%s\n' "$CW_SUDO_PW" | sudo -S -p '' "$@"; }
        fi
        if ! do_sudo true; then
            echo "[clockwork-update] sudo authentication failed"
            exit 1
        fi
        STAGE=$(mktemp)
        trap 'rm -f "$STAGE"' EXIT
        printf %%s %s | base64 -d > "$STAGE"
        do_sudo mkdir -m 700 "$DIR"
        do_sudo install -m 700 -o root -g root "$STAGE" "$DIR/run.sh"
        if command -v systemd-run >/dev/null 2>&1; then
            do_sudo systemd-run --quiet --collect --unit="clockwork-update-$JOB" /bin/bash "$DIR/run.sh" "$DIR" %s %s
        else
            # Detach completely: nothing may keep this SSH channel's stdio open.
            { do_sudo setsid nohup /bin/bash "$DIR/run.sh" "$DIR" %s %s; } >/dev/null 2>&1 </dev/null &
        fi
        echo "[clockwork-update] Started job $JOB on $(hostname)"
        echo "UPDATE_STARTED"
        BASH,
            $job,
            escapeshellarg($runner),
            escapeshellarg($rebootAt === '' ? '-' : $rebootAt),
            $alwaysReboot ? '1' : '0',
            escapeshellarg($rebootAt === '' ? '-' : $rebootAt),
            $alwaysReboot ? '1' : '0',
        );
    }

    protected function buildPollScript(string $job): string
    {
        return sprintf(<<<'BASH'
        DIR=/var/tmp/clockwork-update-%s
        if sudo -n true 2>/dev/null; then
            do_sudo() { sudo "$@"; }
        else
            do_sudo() { printf '%%s\n' "$CW_SUDO_PW" | sudo -S -p '' "$@"; }
        fi
        if do_sudo test -f "$DIR/status"; then
            echo "UPDATE_DONE"
            do_sudo cat "$DIR/log"
            do_sudo rm -rf "$DIR"
        elif do_sudo test -d "$DIR"; then
            echo "UPDATE_RUNNING"
        else
            echo "UPDATE_MISSING"
        fi
        BASH, $job);
    }

    /**
     * The update itself, run as root by the detached job. Arguments: the
     * job directory, the reboot time (HH:MM or "-") and 1/0 for "always
     * reboot". Sentinel strings (STATUS:, REBOOT_REQUIRED:,
     * REBOOT_SCHEDULED:, NGINX_POST_UPGRADE:) tell the PHP side what
     * happened.
     *
     * No `set -e`: a failed apt step must not skip the nginx check below
     * it (a half-finished upgrade is exactly when nginx is most likely to
     * be down). apt's exit status is captured instead, and the status file
     * is always written, even if the script dies early.
     */
    protected function buildRunnerScript(): string
    {
        return <<<'BASH'
        #!/bin/bash
        DIR=$1
        CW_REBOOT_AT=$2
        CW_ALWAYS_REBOOT=$3
        [ "$CW_REBOOT_AT" = "-" ] && CW_REBOOT_AT=
        exec >"$DIR/log" 2>&1 </dev/null
        APT_RC=99
        trap 'echo "$APT_RC" > "$DIR/status.tmp" && mv -f "$DIR/status.tmp" "$DIR/status"' EXIT

        echo "[clockwork-update] Starting on $(hostname)"
        export DEBIAN_FRONTEND=noninteractive

        echo "[clockwork-update] apt-get update"
        apt-get update -qq
        APT_RC=$?
        if [ "$APT_RC" -eq 0 ]; then
            echo "[clockwork-update] apt-get upgrade"
            apt-get -y -o Dpkg::Options::="--force-confold" -o Dpkg::Options::="--force-confdef" upgrade
            APT_RC=$?
        fi
        if [ "$APT_RC" -ne 0 ]; then
            echo "[clockwork-update] apt exited with status $APT_RC"
        fi

        # nginx postinst can return success even when the new daemon failed to
        # start — major version jumps (e.g. 1.28 → 1.30) bit the whole fleet on
        # 2026-05-16. Self-heal by attempting a single restart, then surface
        # the truth to the PHP caller via the NGINX_POST_UPGRADE sentinel.
        # Runs whether or not apt succeeded.
        if systemctl list-unit-files nginx.service >/dev/null 2>&1; then
            NGINX_STATE="$(systemctl is-active nginx 2>&1 || true)"
            if [ "$NGINX_STATE" = "active" ]; then
                echo "NGINX_POST_UPGRADE: active"
            else
                echo "[clockwork-update] nginx is '$NGINX_STATE' after upgrade — attempting reset-failed + start"
                systemctl reset-failed nginx >/dev/null 2>&1 || true
                if systemctl start nginx; then
                    NGINX_STATE="$(systemctl is-active nginx 2>&1 || true)"
                    if [ "$NGINX_STATE" = "active" ]; then
                        echo "NGINX_POST_UPGRADE: recovered"
                    else
                        echo "NGINX_POST_UPGRADE: failed (still $NGINX_STATE after start)"
                    fi
                else
                    echo "NGINX_POST_UPGRADE: failed (start command exited non-zero)"
                fi
            fi
        else
            echo "NGINX_POST_UPGRADE: absent"
        fi

        if [ "$APT_RC" -ne 0 ]; then
            echo "REBOOT_SCHEDULED: no"
            echo "STATUS: update-failed (apt exit $APT_RC)"
            exit 0
        fi

        if [ "${CW_ALWAYS_REBOOT:-0}" = "1" ] || [ -f /var/run/reboot-required ]; then
            if [ -f /var/run/reboot-required ]; then
                echo "REBOOT_REQUIRED: yes"
            else
                echo "REBOOT_REQUIRED: no"
            fi

            if [ -n "${CW_REBOOT_AT:-}" ]; then
                echo "[clockwork-update] scheduling reboot for ${CW_REBOOT_AT} server-local time"
                # 'shutdown -r HH:MM' interprets a time in the past as "tomorrow" — that's
                # the OS behavior; we surface the chosen time to the user upstream.
                shutdown -r "${CW_REBOOT_AT}" "Clockwork-scheduled reboot for kernel/security update" || true
                echo "REBOOT_SCHEDULED: yes"
            else
                # No explicit time set — reboot in one minute, which leaves
                # time for the result to be collected first.
                echo "[clockwork-update] rebooting in +1 minute"
                shutdown -r +1 "Clockwork auto-reboot after updates" || true
                echo "REBOOT_SCHEDULED: yes"
            fi
        else
            echo "REBOOT_REQUIRED: no"
            echo "REBOOT_SCHEDULED: no"
        fi

        echo "STATUS: update-complete"
        BASH;
    }

    /**
     * Schedule (or trigger) a reboot. Decoupled from the apt-get path — caller may want
     * to reboot a box that's already up-to-date but has /var/run/reboot-required from a
     * prior unattended-upgrade.
     *
     * $atHHMM = null   → reboot in ~1 minute (`shutdown -r +1`). The +1 gives SSH time
     *                    to return cleanly before the box drops.
     * $atHHMM = "HH:MM" → schedule for that server-local clock time. shutdown(8) treats
     *                    a past time as "tomorrow" — same behaviour as the update path.
     *
     * @return array{ok: bool, output: string, message: string, scheduled_for: ?string}
     */
    public function reboot(Server $server, ?string $atHHMM = null): array
    {
        if ($atHHMM !== null && ! preg_match(self::REBOOT_TIME_PATTERN, $atHHMM)) {
            return [
                'ok' => false,
                'output' => '',
                'message' => "Invalid time format: {$atHHMM} (expected HH:MM)",
                'scheduled_for' => null,
            ];
        }

        try {
            $session = $this->ssh->connect($server);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'output' => '',
                'message' => 'SSH connect failed: '.$e->getMessage(),
                'scheduled_for' => null,
            ];
        }

        $when = $atHHMM ?? '+1';
        $script = 'CW_REBOOT_WHEN='.escapeshellarg($when)."\n".$this->buildRebootScript();

        $output = SshClient::runPrivileged($session, $server->ssh_password, $script, 30);
        $session->disconnect();

        $ok = str_contains($output, 'STATUS: reboot-scheduled');

        return [
            'ok' => $ok,
            'output' => $output,
            'message' => $ok
                ? ($atHHMM === null
                    ? "Reboot starting in ~1 minute on {$server->name}."
                    : "Reboot scheduled for {$atHHMM} server-local on {$server->name}.")
                : "Reboot command failed on {$server->name}.",
            'scheduled_for' => $when,
        ];
    }

    /**
     * @return array{ok: bool, output: string, message: string}
     */
    public function cancelReboot(Server $server): array
    {
        try {
            $session = $this->ssh->connect($server);
        } catch (\Throwable $e) {
            return ['ok' => false, 'output' => '', 'message' => 'SSH connect failed: '.$e->getMessage()];
        }

        $script = <<<'BASH'
        #!/usr/bin/env bash
        if sudo -n true 2>/dev/null; then
            sudo shutdown -c 2>&1 || true
        else
            printf '%s\n' "$CW_SUDO_PW" | sudo -S shutdown -c 2>&1 || true
        fi
        echo "STATUS: cancel-issued"
        BASH;

        $output = SshClient::runPrivileged($session, $server->ssh_password, $script, 15);
        $session->disconnect();

        return [
            'ok' => str_contains($output, 'STATUS: cancel-issued'),
            'output' => $output,
            'message' => "Cancel issued on {$server->name}.",
        ];
    }

    protected function buildRebootScript(): string
    {
        return <<<'BASH'
        #!/usr/bin/env bash
        set -e

        if sudo -n true 2>/dev/null; then
            SUDO_PREFIX="sudo"
        else
            if [ -z "${CW_SUDO_PW:-}" ]; then
                echo "[clockwork-reboot] sudo requires a password but CW_SUDO_PW is empty — aborting"
                exit 1
            fi
            SUDO_PREFIX='sudo -S'
        fi

        do_sudo() {
            if [ "$SUDO_PREFIX" = "sudo" ]; then
                sudo "$@"
            else
                printf '%s\n' "$CW_SUDO_PW" | sudo -S "$@"
            fi
        }

        if [ -z "${CW_REBOOT_WHEN:-}" ]; then
            echo "[clockwork-reboot] no time supplied — aborting"
            exit 1
        fi

        echo "[clockwork-reboot] scheduling reboot for ${CW_REBOOT_WHEN} on $(hostname)"
        do_sudo shutdown -r "${CW_REBOOT_WHEN}" "Clockwork-initiated reboot" || {
            echo "[clockwork-reboot] shutdown command failed"
            exit 1
        }
        echo "STATUS: reboot-scheduled"
        BASH;
    }

    public function checkRebootRequired(Server $server): ?bool
    {
        $state = $this->probeRebootState($server);

        return $state === null ? null : $state['required'];
    }

    /**
     * Single round-trip probe: checks /var/run/reboot-required AND uptime.
     *
     * /var/run is tmpfs (memory-only) and is wiped on reboot — so the file only exists
     * when a kernel/libc has been installed *since* the last boot. Combined with uptime
     * we can give the user the right narrative: "rebooted X ago, all clean" vs "just
     * rebooted but another kernel is already pending — second reboot needed".
     *
     * @return ?array{required: bool, uptime_seconds: int}
     */
    public function probeRebootState(Server $server): ?array
    {
        try {
            $output = $this->ssh->exec(
                $server,
                '(test -f /var/run/reboot-required && echo yes || echo no); awk \'{print $1}\' /proc/uptime',
            );
        } catch (\Throwable) {
            return null;
        }

        $lines = preg_split('/\r?\n/', trim($output)) ?: [];
        if (count($lines) < 2) {
            return null;
        }

        return [
            'required' => trim($lines[0]) === 'yes',
            'uptime_seconds' => (int) round((float) trim($lines[1])),
        ];
    }
}
