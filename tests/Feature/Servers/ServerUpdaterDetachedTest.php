<?php

use App\Models\Server;
use App\Services\Servers\ServerUpdater;
use App\Services\Ssh\SshClient;
use Tests\Fixtures\FakeSsh2;

/*
| ServerUpdater runs apt detached on the server and polls for its log.
| The runner script itself is executed locally against stub apt-get /
| systemctl / shutdown binaries to prove a failed upgrade still reaches the
| nginx check and always writes a status file.
*/

function updaterRunnerScript(): string
{
    $o = (new ReflectionClass(ServerUpdater::class))->newInstanceWithoutConstructor();

    return (new ReflectionMethod($o, 'buildRunnerScript'))->invoke($o);
}

/**
 * @param  array<string, string>  $stubs  binary name => shell body
 * @return array{log: string, status: string}
 */
function updaterRunLocally(array $stubs): array
{
    $tmp = sys_get_temp_dir().'/cw-updater-'.bin2hex(random_bytes(4));
    mkdir($tmp.'/bin', 0700, true);
    mkdir($tmp.'/job', 0700);
    foreach ($stubs as $name => $body) {
        file_put_contents("{$tmp}/bin/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$tmp}/bin/{$name}", 0755);
    }
    file_put_contents($tmp.'/run.sh', updaterRunnerScript());

    $proc = proc_open(['/bin/bash', $tmp.'/run.sh', $tmp.'/job', '-', '0'], [], $pipes, null, ['PATH' => $tmp.'/bin:/usr/bin:/bin']);
    proc_close($proc);

    $result = ['log' => (string) @file_get_contents($tmp.'/job/log'), 'status' => trim((string) @file_get_contents($tmp.'/job/status'))];
    exec('rm -rf '.escapeshellarg($tmp));

    return $result;
}

it('still checks and restarts nginx when apt-get upgrade fails, and records apt\'s exit status', function () {
    $run = updaterRunLocally([
        'apt-get' => 'case "$*" in *upgrade*) echo "dpkg: error processing package nginx"; exit 100;; esac; exit 0',
        'systemctl' => 'case "$1" in list-unit-files) exit 0;; is-active) [ -f "$0.started" ] && { echo active; exit 0; }; echo failed; exit 3;; start) touch "$0.started"; exit 0;; esac; exit 0',
        'shutdown' => 'echo "shutdown should not run" ; exit 0',
    ]);

    expect($run['status'])->toBe('100')
        ->and($run['log'])->toContain('NGINX_POST_UPGRADE: recovered')
        ->toContain('STATUS: update-failed (apt exit 100)')
        ->not->toContain('STATUS: update-complete')
        ->not->toContain('shutdown should not run');
});

it('reports a clean run as complete', function () {
    $run = updaterRunLocally([
        'apt-get' => 'exit 0',
        'systemctl' => 'case "$1" in is-active) echo active;; esac; exit 0',
        'shutdown' => 'exit 0',
    ]);

    expect($run['status'])->toBe('0')
        ->and($run['log'])->toContain('NGINX_POST_UPGRADE: active')
        ->toContain('STATUS: update-complete');
});

it('starts the job, polls until it finishes, and parses the collected log', function () {
    config(['clockwork.ssh.update_poll_seconds' => 0]);
    $server = Server::factory()->create(['ssh_password' => 'sudo-pass-fixture']);
    $start = new FakeSsh2(fn () => "[clockwork-update] Started job x\nUPDATE_STARTED\n");

    $polls = 0;
    $this->mock(SshClient::class, function ($mock) use ($start, &$polls) {
        $mock->shouldReceive('connect')->once()->andReturn($start);
        $mock->shouldReceive('execPrivileged')->andReturnUsing(function ($server, string $script) use (&$polls) {
            $polls++;
            expect($script)->toContain('/var/tmp/clockwork-update-');

            return $polls < 3
                ? "UPDATE_RUNNING\n"
                : "UPDATE_DONE\nNGINX_POST_UPGRADE: active\nREBOOT_REQUIRED: no\nREBOOT_SCHEDULED: no\nSTATUS: update-complete\n";
        });
    });

    $result = app(ServerUpdater::class)->update($server);

    expect($polls)->toBe(3)
        ->and($result['ok'])->toBeTrue()
        ->and($result['nginx_state_after'])->toBe('active')
        ->and($start->commands[0])->toContain('systemd-run')
        ->toContain('setsid nohup')
        ->not->toContain('sudo-pass-fixture');
});

it('reports a job that is still running at the deadline without claiming success', function () {
    config(['clockwork.ssh.update_poll_seconds' => 0, 'clockwork.ssh.update_max_minutes' => 1]);
    $server = Server::factory()->create(['ssh_password' => 'sudo-pass-fixture']);

    $this->mock(SshClient::class, function ($mock) {
        $mock->shouldReceive('connect')->andReturn(new FakeSsh2(fn () => "UPDATE_STARTED\n"));
        $mock->shouldReceive('execPrivileged')->andReturn("UPDATE_RUNNING\n");
    });

    $updater = new class(app(SshClient::class)) extends ServerUpdater
    {
        public int $polls = 0;

        protected function waitForJob(Server $server, string $job): ?string
        {
            // Same loop, bounded by poll count instead of wall time.
            for ($i = 0; $i < 3; $i++) {
                $this->polls++;
                $out = $this->ssh->execPrivileged($server, $this->buildPollScript($job), 60);
                if (str_contains($out, 'UPDATE_DONE')) {
                    return $out;
                }
            }

            return null;
        }
    };

    $result = $updater->update($server);

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toContain('still running')
        ->and($updater->polls)->toBe(3);
});
