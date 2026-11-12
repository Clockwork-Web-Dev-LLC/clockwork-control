<?php

use App\Models\Server;
use App\Models\Site;
use App\Services\Ssh\SshClient;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiRemedy\Models\AiRemedyRun;
use Modules\AiRemedy\Services\CommandSafetyGuard;
use Modules\AiRemedy\Services\RemedyExecutor;
use Modules\AiRemedy\Services\RunApprovalPolicy;
use Modules\AiRemedy\Services\ServerSiteContext;
use Modules\Core\ModuleStateResolver;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(ModuleStateResolver::class)->flush();
});

/**
 * A run whose telemetry captured the given processes (pid => command).
 *
 * @param  array<int, string>  $processes
 */
function airhRunWithProcesses(Server $server, array $commands, array $processes, array $overrides = []): AiRemedyRun
{
    $top = [];
    foreach ($processes as $pid => $command) {
        $top[] = ['user' => 'example', 'pid' => (string) $pid, 'cpu_pct' => '95.0', 'mem_pct' => '1.0', 'command' => $command];
    }

    return AiRemedyRun::create(array_merge([
        'trigger_type' => AiRemedyRun::TRIGGER_SERVER_SPIKE,
        'status' => AiRemedyRun::STATUS_ANALYZED,
        'server_id' => $server->id,
        'actor' => 'interactive',
        'model_used' => 'anthropic/claude-sonnet-4.5',
        'safety_tier' => AiRemedyRun::TIER_2_CAUTIOUS,
        'proposed_commands' => $commands,
        'telemetry_snapshot' => ['top_cpu' => $top, 'top_mem' => []],
        'started_at' => now(),
    ], $overrides));
}

test('guard classifies allowlisted commands with the expected default tier', function (string $command, string $tier) {
    $result = app(CommandSafetyGuard::class)->evaluate($command);

    expect($result['allowed'])->toBeTrue()
        ->and($result['tier'])->toBe($tier);
})->with([
    ['sudo systemctl reload nginx', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo systemctl reload php8.3-fpm', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo nginx -t', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo logrotate -f /etc/logrotate.d/nginx', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo renice -n 19 -p 4242', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo renice 10 4242', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo ionice -c 3 -p 4242', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo ionice -c 2 -p 4242', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo -u example wp cache flush --path=/sites/example.test/files', CommandSafetyGuard::TIER_1_SAFE],
    ['rm -f /sites/example.test/files/.maintenance', CommandSafetyGuard::TIER_1_SAFE],
    ['sudo systemctl restart nginx', CommandSafetyGuard::TIER_2_CAUTIOUS],
    ['sudo service php8.3-fpm restart', CommandSafetyGuard::TIER_2_CAUTIOUS],
    ['sudo kill -15 4242', CommandSafetyGuard::TIER_2_CAUTIOUS],
    ['sudo kill -TERM 4242 4243', CommandSafetyGuard::TIER_2_CAUTIOUS],
    ['sudo kill -9 4242', CommandSafetyGuard::TIER_2_CAUTIOUS],
    ['sudo systemctl restart mysql', CommandSafetyGuard::TIER_2_CAUTIOUS],
    ['sudo -u example wp plugin deactivate hello-dolly --path=/sites/example.test/files', CommandSafetyGuard::TIER_2_CAUTIOUS],
]);

test('guard rejects dangerous or malformed commands', function (string $command) {
    $result = app(CommandSafetyGuard::class)->evaluate($command);

    expect($result['allowed'])->toBeFalse()
        ->and($result['tier'])->toBe(CommandSafetyGuard::TIER_3_PROHIBITED);
})->with([
    // Process targets that are never a runaway worker.
    'kill init' => ['sudo kill -15 1'],
    'kill process group' => ['sudo kill -15 0'],
    'kill init among others' => ['sudo kill -TERM 1 812 813 814'],
    'kill negative pid' => ['sudo kill -15 -1'],
    'force kill init' => ['sudo kill -9 1'],
    'renice init' => ['sudo renice 19 1'],
    'renice negative' => ['sudo renice -n -5 -p 4242'],
    'renice to zero' => ['sudo renice -n 0 -p 4242'],
    'ionice realtime' => ['sudo ionice -c 1 -p 4242'],
    'ionice init' => ['sudo ionice -c 3 -p 1'],
    // Shell metacharacters.
    'semicolon' => ['sudo nginx -t; id'],
    'and' => ['sudo nginx -t && id'],
    'or' => ['sudo nginx -t || id'],
    'pipe' => ['sudo nginx -t | sh'],
    'backticks' => ['sudo systemctl reload `id`'],
    'subshell' => ['sudo systemctl reload $(id)'],
    'newline' => ["sudo nginx -t\nid"],
    'carriage return' => ["sudo nginx -t\rid"],
    'redirect out' => ['sudo nginx -t > /tmp/x'],
    'redirect in' => ['sudo nginx -t < /tmp/x'],
    'traversal' => ['rm -f /sites/example.test/../../etc/.maintenance'],
    // Binaries and wrappers outside the allowlist.
    'absolute binary path' => ['sudo /usr/sbin/nginx -t'],
    'absolute kill' => ['sudo /bin/kill -15 4242'],
    'bash -c' => ['sudo bash -c id'],
    'xargs' => ['sudo xargs kill'],
    'env prefix' => ['env X=1 sudo nginx -t'],
    'sudo env' => ['sudo env X=1 nginx -t'],
    'allow-root' => ['wp cache flush --allow-root --path=/sites/example.test/files'],
    'require' => ['sudo -u example wp cache flush --require=/tmp/x.php --path=/sites/example.test/files'],
    'exec' => ['sudo -u example wp cache flush --exec=phpinfo --path=/sites/example.test/files'],
    // Site binding.
    'duplicate path' => ['sudo -u example wp cache flush --path=/sites/example.test/files --path=/tmp/evil'],
    'duplicate path plugin' => ['sudo -u example wp plugin deactivate hello-dolly --path=/sites/example.test/files --path=/tmp/evil'],
    'wp as root' => ['sudo -u root wp cache flush --path=/sites/example.test/files'],
    'plugin as root' => ['sudo -u root wp plugin deactivate hello-dolly --path=/sites/example.test/files'],
]);

test('an explicit stored tier rule still overrides the safer code default', function () {
    app(Settings::class)->put('clockwork.ai_remedy.safety_tier_rules', ['graceful_kill' => CommandSafetyGuard::TIER_1_SAFE]);

    expect(app(CommandSafetyGuard::class)->evaluate('sudo kill -15 4242')['tier'])->toBe(CommandSafetyGuard::TIER_1_SAFE)
        // Even a stored Tier 1 rule never lets init be signalled.
        ->and(app(CommandSafetyGuard::class)->evaluate('sudo kill -15 1')['allowed'])->toBeFalse();
});

test('process commands must target PIDs captured in the run telemetry and not core daemons', function () {
    $server = Server::factory()->create();
    $policy = app(RunApprovalPolicy::class);
    $run = airhRunWithProcesses($server, ['sudo kill -15 4242'], [
        4242 => 'php /sites/example.test/files/wp-cron.php',
        812 => 'nginx: master process /usr/sbin/nginx -g daemon on;',
        900 => '/usr/sbin/mysqld',
        901 => 'sshd: /usr/sbin/sshd -D [listener] 0 of 10-100 startups',
        902 => 'php-fpm: master process (/etc/php/8.3/fpm/php-fpm.conf)',
    ]);

    expect($policy->pidProblem('sudo kill -15 4242', $run))->toBeNull()
        ->and($policy->pidProblem('sudo renice -n 19 -p 4242', $run))->toBeNull()
        ->and($policy->pidProblem('sudo systemctl reload nginx', $run))->toBeNull()
        ->and($policy->pidProblem('sudo kill -15 4242 5555', $run))->toContain('PID 5555')
        ->and($policy->pidProblem('sudo ionice -c 3 -p 7777', $run))->toContain('PID 7777')
        ->and($policy->pidProblem('sudo kill -15 812', $run))->toContain('core service process')
        ->and($policy->pidProblem('sudo kill -15 900', $run))->toContain('core service process')
        ->and($policy->pidProblem('sudo kill -15 901', $run))->toContain('core service process')
        ->and($policy->pidProblem('sudo renice -n 19 -p 902', $run))->toContain('core service process');

    $review = $policy->review($run);
    expect($review['commands'][0]['allowed'])->toBeTrue();

    $unknown = airhRunWithProcesses($server, ['sudo kill -15 5555'], [4242 => 'php worker']);
    expect($policy->review($unknown)['commands'][0]['allowed'])->toBeFalse();
});

test('process commands are refused once the diagnosis is older than the PID window', function () {
    config(['clockwork.ai_remedy.pid_command_max_age_minutes' => 10]);
    $server = Server::factory()->create();
    $run = airhRunWithProcesses($server, ['sudo kill -15 4242', 'sudo systemctl reload nginx'], [4242 => 'php worker'], [
        'started_at' => now()->subMinutes(11),
    ]);

    $policy = app(RunApprovalPolicy::class);
    expect($policy->pidProblem('sudo kill -15 4242', $run))->toContain('more than 10 minutes old')
        // Non-PID commands keep the normal, longer approval window.
        ->and($policy->blockedReason($run))->toBeNull()
        ->and($policy->pidProblem('sudo systemctl reload nginx', $run))->toBeNull();
});

test('the executor refuses a kill for a PID the telemetry never showed, without connecting', function () {
    $server = Server::factory()->create();
    $run = airhRunWithProcesses($server, ['sudo kill -15 5555'], [4242 => 'php worker']);

    $ssh = Mockery::mock(SshClient::class);
    $ssh->shouldNotReceive('connect');
    app()->instance(SshClient::class, $ssh);

    $result = app(RemedyExecutor::class)->execute($run, null, [], null);

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toContain('PID 5555')
        ->and($run->fresh()->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
});

test('site commands take exactly one path and need a recorded site user', function () {
    $server = Server::factory()->create();
    Site::factory()->create([
        'server_id' => $server->id, 'domain' => 'example.test', 'site_user' => 'example',
        'wp_path' => '/sites/example.test/files', 'is_inactive' => false,
    ]);
    Site::factory()->create([
        'server_id' => $server->id, 'domain' => 'nouser.example', 'site_user' => null,
        'wp_path' => '/sites/nouser.example/files', 'is_inactive' => false,
    ]);
    $ctx = app(ServerSiteContext::class);

    expect($ctx->problem('sudo -u example wp cache flush --path=/sites/example.test/files', $server))->toBeNull()
        ->and($ctx->problem('sudo -u example wp cache flush --path=/sites/example.test/files --path=/tmp/evil', $server))->toContain('exactly one --path')
        ->and($ctx->problem('wp cache flush --path=/sites/nouser.example/files', $server))->toContain('no site user')
        ->and($ctx->problem('sudo -u www-data wp cache flush --path=/sites/nouser.example/files', $server))->toContain('no site user')
        ->and($ctx->suggestion('wp cache flush --path=/sites/nouser.example/files', $server))->toBeNull()
        // .maintenance removal doesn't run site PHP, so it still works without a site user.
        ->and($ctx->problem('rm -f /sites/nouser.example/files/.maintenance', $server))->toBeNull();
});
