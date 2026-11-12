<?php

use App\Models\ActionLog;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Ssh\SshClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\AiRemedy\Models\AiRemedyRun;
use Modules\AiRemedy\Services\OpenRouterClient;
use Modules\AiRemedy\Services\RemedyExecutor;
use Modules\AiRemedy\Services\RunApprovalPolicy;
use Modules\AiRemedy\Services\ServerSiteContext;
use Modules\AiRemedy\Services\ServerTelemetryCollector;
use Modules\AiRemedy\Services\SpinupWpServiceRoute;
use Modules\Core\ModuleStateResolver;
use Modules\Core\Support\WebhookChatNotifier;
use Modules\Mattermost\MattermostNotifier;
use Modules\SpinupWp\SpinupWpClient;
use phpseclib3\Net\SSH2;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RefreshDatabase::class, RendersAuthenticatedPages::class);

const AIR_TIER1_A = 'sudo systemctl reload php8.3-fpm';
const AIR_TIER1_B = 'sudo nginx -t';
const AIR_TIER2 = 'sudo systemctl restart mysql';
const AIR_TIER3 = 'rm -rf /var/www';

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->mockIssueCounterZero();
    app(ModuleStateResolver::class)->flush();
    $this->server = Server::factory()->create(['name' => 'web-01', 'hostname' => '203.0.113.10']);
});

function airCopilotRun(Server $server, array $overrides = []): AiRemedyRun
{
    return AiRemedyRun::create(array_merge([
        'trigger_type' => AiRemedyRun::TRIGGER_SERVER_SPIKE,
        'status' => AiRemedyRun::STATUS_ANALYZED,
        'server_id' => $server->id,
        'actor' => 'interactive',
        'model_used' => 'anthropic/claude-sonnet-4.5',
        'diagnosis_summary' => 'PHP-FPM pool saturated.',
        'root_cause' => 'Worker pool exhausted',
        'safety_tier' => AiRemedyRun::TIER_2_CAUTIOUS,
        'proposed_commands' => [AIR_TIER1_A, AIR_TIER1_B, AIR_TIER2],
        'started_at' => now(),
    ], $overrides));
}

/**
 * Fake SSH: record every command actually executed; optional per-command exit codes.
 *
 * @param  list<string>  $executed
 * @param  array<string, int>  $exitCodes
 * @param  list<string>  $timesOut  commands that run out of time
 */
function airFakeSsh(array &$executed, array $exitCodes = [], array $timesOut = []): void
{
    $session = Mockery::mock(SSH2::class);
    $last = null;
    $session->shouldReceive('setTimeout');
    $session->shouldReceive('getTimeout')->andReturn(30);
    $session->shouldReceive('exec')->andReturnUsing(function ($cmd) use (&$executed, &$last) {
        $executed[] = $cmd;
        $last = $cmd;

        return "ok: {$cmd}";
    });
    // Privileged (sudo) commands go through SshClient::runPrivileged(): exec
    // without reading, password on stdin, then read until the channel closes.
    $session->shouldReceive('write')->andReturnUsing(function ($data) use (&$executed) {
        $executed['stdin'] = ($executed['stdin'] ?? '').$data;
    });
    $session->shouldReceive('sendEOF');
    $session->shouldReceive('read')->andReturn(true);
    $session->shouldReceive('isTimeout')->andReturnUsing(function () use (&$last, $timesOut) {
        return in_array($last, $timesOut, true);
    });
    $session->shouldReceive('getExitStatus')->andReturnUsing(function () use (&$last, $exitCodes) {
        return $exitCodes[$last] ?? 0;
    });
    $session->shouldReceive('disconnect');

    $ssh = Mockery::mock(SshClient::class);
    $ssh->shouldReceive('connect')->andReturn($session);
    app()->instance(SshClient::class, $ssh);

    $collector = Mockery::mock(ServerTelemetryCollector::class);
    $collector->shouldReceive('collect')->andReturn(['ok' => true, 'loadavg' => [0.5, 0.6, 0.7]]);
    app()->instance(ServerTelemetryCollector::class, $collector);
}

test('admin runs a chosen subset of a copilot fix and skipped commands are recorded', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server);

    $response = $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [
            ['index' => 0, 'command' => AIR_TIER1_A],
            ['index' => 2, 'command' => AIR_TIER2],
        ],
    ]);

    $response->assertOk()->assertJsonPath('ok', true);
    expect($executed)->toBe([AIR_TIER1_A, AIR_TIER2]);

    $run->refresh();
    expect($run->status)->toBe(AiRemedyRun::STATUS_RESOLVED);
    expect($run->approved_commands)->toBe([AIR_TIER1_A, AIR_TIER2]);

    $log = ActionLog::where('action_type', 'ai_remediation')->sole();
    expect($log->details['approved_by_user_id'])->toBe($this->admin->id);
    expect(collect($log->details['decisions'])->pluck('decision', 'index')->all())
        ->toBe([0 => 'run', 1 => 'skipped', 2 => 'run']);
    expect($log->details['results'])->toHaveCount(2);
    expect($log->details['results'][0]['exit_status'])->toBe(0);
});

test('edited commands are recorded with the original and re-checked by the safety guard', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server);

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => 'sudo systemctl reload php8.2-fpm']],
    ])->assertOk();

    $decision = collect(ActionLog::sole()->details['decisions'])->firstWhere('index', 0);
    expect($decision['decision'])->toBe('edited');
    expect($decision['original_command'])->toBe(AIR_TIER1_A);

    // An edit into something prohibited is refused before anything runs.
    $executed = [];
    $run2 = airCopilotRun($this->server);
    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run2), [
        'selected' => [['index' => 0, 'command' => AIR_TIER3]],
    ])->assertStatus(422);
    expect($executed)->toBe([]);
    expect($run2->fresh()->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
});

test('a run can only be executed once', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server);
    $payload = ['selected' => [['index' => 0, 'command' => AIR_TIER1_A]]];

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), $payload)->assertOk();
    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), $payload)
        ->assertStatus(409)
        ->assertJsonPath('ok', false);

    expect($executed)->toBe([AIR_TIER1_A]);
});

test('shadow and simulation runs cannot be executed even with a hand-crafted request', function (string $actor) {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server, ['actor' => $actor]);

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => AIR_TIER1_A]],
    ])->assertStatus(409);

    expect($executed)->toBe([]);
    expect($run->fresh()->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
})->with(['watch_mode', 'simulation']);

test('diagnoses older than the age limit are refused', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server, ['started_at' => now()->subMinutes(RunApprovalPolicy::MAX_AGE_MINUTES + 1)]);

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => AIR_TIER1_A]],
    ])->assertStatus(409)->assertJsonFragment(['ok' => false]);

    expect($executed)->toBe([]);
});

test('blank, empty, and out-of-range selections are rejected', function (array $selected) {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server);

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), ['selected' => $selected])
        ->assertStatus(422);

    expect($executed)->toBe([]);
    expect($run->fresh()->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
})->with([
    'nothing selected' => [[]],
    'blank command' => [[['index' => 0, 'command' => '   ']]],
    'index out of range' => [[['index' => 9, 'command' => AIR_TIER1_A]]],
    'duplicate index' => [[['index' => 0, 'command' => AIR_TIER1_A], ['index' => 0, 'command' => AIR_TIER1_A]]],
]);

test('another fix already running on the same server blocks execution', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server);

    $lock = Cache::lock("ai-remedy:execute:server:{$this->server->id}", 60);
    expect($lock->get())->toBeTrue();

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => AIR_TIER1_A]],
    ])->assertStatus(409);

    $lock->release();
    expect($executed)->toBe([]);
    expect($run->fresh()->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
});

test('a failing command stops the run and later selected commands are recorded as not run', function () {
    $executed = [];
    airFakeSsh($executed, [AIR_TIER1_A => 1]);
    $run = airCopilotRun($this->server);

    $response = $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => AIR_TIER1_A], ['index' => 1, 'command' => AIR_TIER1_B]],
    ]);

    $response->assertStatus(422);
    expect($executed)->toBe([AIR_TIER1_A]);
    expect($response->json('results.1.not_run'))->toBeTrue();
    expect($run->fresh()->status)->toBe(AiRemedyRun::STATUS_FAILED);
});

test('a command that times out fails the run instead of reading a stale exit status', function () {
    $executed = [];
    // getExitStatus() would report 0 (left over from an earlier command).
    airFakeSsh($executed, [], [AIR_TIER1_A]);
    $run = airCopilotRun($this->server);

    $response = $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => AIR_TIER1_A], ['index' => 1, 'command' => AIR_TIER1_B]],
    ]);

    $response->assertStatus(422);
    expect($executed)->toBe([AIR_TIER1_A]);
    expect($response->json('results.0.timed_out'))->toBeTrue();
    expect($response->json('results.0.exit_status'))->toBeNull();
    expect($response->json('results.1.not_run'))->toBeTrue();
    expect($run->fresh()->status)->toBe(AiRemedyRun::STATUS_FAILED);
    expect($run->fresh()->error_message)->toContain('timed out');
});

test('operators cannot execute fixes', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server);

    $this->actingAs(User::factory()->operator()->create())
        ->postJson(route('ai-remedy.execute', $run), ['selected' => [['index' => 0, 'command' => AIR_TIER1_A]]])
        ->assertForbidden();

    expect($executed)->toBe([]);
});

test('legacy commands payload still works and maps by position', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server, ['proposed_commands' => [AIR_TIER1_A]]);

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), ['commands' => [AIR_TIER1_A]])
        ->assertOk();

    expect($executed)->toBe([AIR_TIER1_A]);
});

test('review payload classifies each command and gates the run button', function () {
    $run = airCopilotRun($this->server, ['proposed_commands' => [AIR_TIER1_A, AIR_TIER2, AIR_TIER3]]);
    $policy = app(RunApprovalPolicy::class);

    $review = $policy->review($run, $this->admin);
    expect($review['executable'])->toBeTrue();
    expect($review['can_execute'])->toBeTrue();
    expect(array_column($review['commands'], 'tier'))->toBe(['tier_1_safe', 'tier_2_cautious', 'tier_3_prohibited']);
    expect(array_column($review['commands'], 'allowed'))->toBe([true, true, false]);

    expect($policy->review($run, User::factory()->operator()->create())['can_execute'])->toBeFalse();

    $watch = airCopilotRun($this->server, ['actor' => 'watch_mode']);
    expect($policy->review($watch, $this->admin)['executable'])->toBeFalse();
});

test('incident log and run page render the approval panel for copilot runs', function () {
    $run = airCopilotRun($this->server);

    $this->actingAs($this->admin)->get(route('ai-remedy.show', $run))
        ->assertOk()
        ->assertSee('Review &amp; run', false)
        ->assertSee('aiRemedyReview(', false);

    $this->actingAs($this->admin)->get(route('ai-remedy.index'))
        ->assertOk()
        ->assertSee('aiRemedyReview(', false);
});

test('manual diagnose stores the guard tier, not the LLM-claimed tier', function () {
    $this->mock(ServerTelemetryCollector::class, function ($mock) {
        $mock->shouldReceive('collect')->andReturn(['ok' => true, 'loadavg' => [9, 8, 7], 'cores' => 2]);
    });
    $this->mock(OpenRouterClient::class, function ($mock) {
        $mock->shouldReceive('getModel')->andReturn('anthropic/claude-sonnet-4.5');
        $mock->shouldReceive('diagnoseServerSpike')->andReturn([
            'ok' => true, 'summary' => 'DB wedged', 'root_cause' => 'mysql', 'is_fixable' => true,
            'safety_tier' => 'tier_1_safe', // LLM claims safe…
            'commands' => [AIR_TIER2],          // …but the guard says Tier 2
            'explanation' => '', 'unfixable_briefing' => null,
            'prompt_tokens' => 1, 'completion_tokens' => 1, 'cost_usd' => 0.0,
        ]);
    });

    $this->actingAs($this->admin)->postJson(route('ai-remedy.server.diagnose', $this->server))
        ->assertOk()
        ->assertJsonPath('review.commands.0.tier', 'tier_2_cautious');

    expect(AiRemedyRun::sole()->safety_tier)->toBe('tier_2_cautious');
});

test('triage alert links to the run and survives site runs without a server', function () {
    config(['clockwork.mattermost.enabled' => true, 'clockwork.mattermost.webhook_url' => 'https://chat.example.test/hooks/x']);
    Http::fake();

    $site = Site::factory()->create(['domain' => 'acme-example.org']);
    $run = airCopilotRun($this->server, ['server_id' => null, 'site_id' => $site->id, 'trigger_type' => AiRemedyRun::TRIGGER_SITE_DOWNTIME]);

    $notifier = app(MattermostNotifier::class);
    expect($notifier)->toBeInstanceOf(WebhookChatNotifier::class);
    $notifier->aiRemedyTriaged($run->fresh());

    Http::assertSent(function ($request) use ($run) {
        $attachment = $request['attachments'][0] ?? [];

        return str_contains($attachment['title'] ?? '', 'acme-example.org')
            && ($attachment['title_link'] ?? null) === route('ai-remedy.show', $run)
            && str_contains($attachment['text'] ?? '', route('ai-remedy.show', $run).'#review');
    });
});

test('sudo commands use the stored sudo password without it appearing in logs or output', function () {
    $executed = [];
    airFakeSsh($executed);
    $this->server->forceFill(['ssh_password' => 'correct-horse-battery'])->save();
    Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'example.test', 'site_user' => 'example', 'wp_path' => null, 'is_inactive' => false]);
    $run = airCopilotRun($this->server->fresh(), ['proposed_commands' => [AIR_TIER1_A, 'rm -f /sites/example.test/files/.maintenance']]);

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [
            ['index' => 0, 'command' => AIR_TIER1_A],
            ['index' => 1, 'command' => 'rm -f /sites/example.test/files/.maintenance'],
        ],
    ])->assertOk();

    // sudo command is wrapped: password on stdin (never in the command string),
    // fed to `sudo -S`, NOPASSWD fallback first.
    expect($executed[0])->toStartWith('bash -c ');
    expect($executed[0])->not->toContain('correct-horse-battery');
    expect($executed['stdin'])->toBe("correct-horse-battery\n");
    expect($executed[0])->toContain('sudo -n true');
    expect($executed[0])->toContain('sudo -S -p');
    expect($executed[0])->toContain('systemctl reload php8.3-fpm');
    // Non-sudo commands run as-is.
    expect($executed[1])->toBe('rm -f /sites/example.test/files/.maintenance');

    $run->refresh();
    expect($run->execution_output)->not->toContain('correct-horse-battery');
    expect(json_encode(ActionLog::sole()->details))->not->toContain('correct-horse-battery');
    expect($run->approved_commands)->toBe([AIR_TIER1_A, 'rm -f /sites/example.test/files/.maintenance']);
});

test('without a stored password sudo commands are sent unchanged', function () {
    $executed = [];
    airFakeSsh($executed);
    $this->server->forceFill(['ssh_password' => null])->save();
    $run = airCopilotRun($this->server->fresh(), ['proposed_commands' => [AIR_TIER1_A]]);

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => AIR_TIER1_A]],
    ])->assertOk();

    expect($executed)->toBe([AIR_TIER1_A]);
});

test('service restarts on SpinupWP servers go through the SpinupWP API, not SSH', function () {
    Http::fake([
        'api.spinupwp.test/*' => Http::response(['event_id' => 4242]),
    ]);
    app()->instance(SpinupWpClient::class, new SpinupWpClient(token: 'fake-token', baseUrl: 'https://api.spinupwp.test'));

    $executed = [];
    airFakeSsh($executed);
    $this->server->forceFill(['spinupwp_id' => 987])->save();
    $run = airCopilotRun($this->server->fresh(), [
        'proposed_commands' => ['sudo systemctl restart php8.3-fpm', 'sudo kill -15 4242'],
        'telemetry_snapshot' => ['top_cpu' => [['user' => 'example', 'pid' => '4242', 'cpu_pct' => '99.0', 'mem_pct' => '1.0', 'command' => 'php /sites/example.test/files/wp-cron.php']]],
    ]);

    $review = app(RunApprovalPolicy::class)->review($run, $this->admin);
    expect(array_column($review['commands'], 'route'))->toBe(['spinupwp_api', 'ssh']);

    $response = $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [
            ['index' => 0, 'command' => 'sudo systemctl restart php8.3-fpm'],
            ['index' => 1, 'command' => 'sudo kill -15 4242'],
        ],
    ]);

    $response->assertOk();
    Http::assertSent(fn ($r) => $r->method() === 'POST'
        && $r->url() === 'https://api.spinupwp.test/servers/987/services/php/restart');
    // Only the kill went over SSH.
    expect($executed)->toHaveCount(1);
    expect($executed[0])->toContain('kill -15 4242');
    expect($response->json('results.0.route'))->toBe('spinupwp_api');
    expect($response->json('results.0.output'))->toContain('event #4242');
    expect($response->json('results.1.route'))->toBe('ssh');
});

test('reload commands and view-only SpinupWP stay on SSH', function () {
    Http::fake();
    app()->instance(SpinupWpClient::class, new SpinupWpClient(token: 'fake-token', baseUrl: 'https://api.spinupwp.test', viewOnly: true));
    $this->server->forceFill(['spinupwp_id' => 987])->save();

    $route = app(SpinupWpServiceRoute::class);
    $server = $this->server->fresh();

    // No reload endpoint in SpinupWP: never turn a graceful reload into a restart.
    expect($route->serviceFor('sudo systemctl reload php8.3-fpm'))->toBeNull();
    expect($route->serviceFor('sudo service nginx restart'))->toBe('nginx');
    expect($route->serviceFor('sudo systemctl restart mariadb'))->toBe('mysql');
    expect($route->serviceFor('sudo systemctl restart apache2'))->toBeNull();
    // View-only mode disables the API route entirely.
    expect($route->applies('sudo systemctl restart nginx', $server))->toBeFalse();
});

test('site commands must target a real site on the server, with a one-click correction', function () {
    Site::factory()->create([
        'server_id' => $this->server->id, 'domain' => 'www.acme-example.org',
        'site_user' => 'acmeexample', 'wp_path' => '/sites/www.acme-example.org/files', 'is_inactive' => false,
    ]);
    $guessed = 'sudo -u acmeexample wp cache flush --path=/var/www/acmeexample/htdocs';
    $run = airCopilotRun($this->server, ['proposed_commands' => [AIR_TIER1_A, $guessed]]);

    $review = app(RunApprovalPolicy::class)->review($run, $this->admin);
    expect($review['commands'][1]['allowed'])->toBeFalse();
    expect($review['commands'][1]['reason'])->toContain("isn't a WordPress site");
    expect($review['commands'][1]['suggestion'])
        ->toBe('sudo -u acmeexample wp cache flush --path=/sites/www.acme-example.org/files');

    // The backend refuses the guessed path even if the UI is bypassed…
    $executed = [];
    airFakeSsh($executed);
    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 1, 'command' => $guessed]],
    ])->assertStatus(422);
    expect($executed)->toBe([]);

    // …and accepts the corrected command, recorded as an edit.
    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 1, 'command' => $review['commands'][1]['suggestion']]],
    ])->assertOk();
    expect($executed[0])->toContain('--path=/sites/www.acme-example.org/files');
    expect(collect(ActionLog::sole()->details['decisions'])->firstWhere('index', 1)['decision'])->toBe('edited');
});

test('site command checks catch wrong users, missing paths, and unknown maintenance files', function () {
    Site::factory()->create([
        'server_id' => $this->server->id, 'domain' => 'www.acme-example.org',
        'site_user' => 'acmeexample', 'wp_path' => null, 'is_inactive' => false,
    ]);
    $ctx = app(ServerSiteContext::class);
    $server = $this->server->fresh();

    expect($ctx->problem('sudo -u acmeexample wp cache flush --path=/sites/www.acme-example.org/files', $server))->toBeNull();
    expect($ctx->problem('sudo -u acmeexample wp cache flush --path=/sites/www.acme-example.org/files/', $server))->toBeNull();
    expect($ctx->problem('sudo -u root wp cache flush --path=/sites/www.acme-example.org/files', $server))->toContain('runs as acmeexample');
    expect($ctx->problem('sudo -u acmeexample wp cache flush', $server))->toContain('--path');
    expect($ctx->problem('rm -f /sites/www.acme-example.org/files/.maintenance', $server))->toBeNull();
    expect($ctx->problem('rm -f /var/www/other/.maintenance', $server))->toContain("isn't a WordPress site");
    // Not a site command: no opinion.
    expect($ctx->problem(AIR_TIER1_A, $server))->toBeNull();
});

test('server spike diagnoses give the model the real site paths and users', function () {
    Site::factory()->create([
        'server_id' => $this->server->id, 'domain' => 'www.acme-example.org',
        'site_user' => 'acmeexample', 'wp_path' => null, 'is_inactive' => false,
    ]);
    $this->mock(ServerTelemetryCollector::class, function ($mock) {
        $mock->shouldReceive('collect')->andReturn(['ok' => true, 'loadavg' => [9, 8, 7], 'cores' => 2]);
    });
    $this->mock(OpenRouterClient::class, function ($mock) {
        $mock->shouldReceive('getModel')->andReturn('anthropic/claude-sonnet-4.5');
        $mock->shouldReceive('diagnoseServerSpike')
            ->withArgs(fn (array $telemetry) => ($telemetry['wordpress_sites'][0] ?? null) === [
                'domain' => 'www.acme-example.org',
                'site_user' => 'acmeexample',
                'wp_path' => '/sites/www.acme-example.org/files',
            ])
            ->once()
            ->andReturn([
                'ok' => true, 'summary' => 's', 'root_cause' => 'r', 'is_fixable' => true, 'safety_tier' => 'tier_1_safe',
                'commands' => [], 'explanation' => '', 'unfixable_briefing' => null,
                'prompt_tokens' => 1, 'completion_tokens' => 1, 'cost_usd' => 0.0,
            ]);
    });

    $this->actingAs($this->admin)->postJson(route('ai-remedy.server.diagnose', $this->server))->assertOk();
});

test('admins can bulk delete runs; executing runs are kept and the deletion is logged', function () {
    $a = airCopilotRun($this->server);
    $b = airCopilotRun($this->server, ['status' => AiRemedyRun::STATUS_RESOLVED]);
    $running = airCopilotRun($this->server, ['status' => AiRemedyRun::STATUS_EXECUTING]);
    $untouched = airCopilotRun($this->server);

    $this->actingAs($this->admin)
        ->from(route('ai-remedy.index'))
        ->delete(route('ai-remedy.runs.destroy'), ['ids' => [$a->id, $b->id, $running->id]])
        ->assertRedirect(route('ai-remedy.index'))
        ->assertSessionHas('status', '2 runs deleted. 1 still executing was kept.');

    expect(AiRemedyRun::pluck('id')->sort()->values()->all())->toBe([$running->id, $untouched->id]);
    $log = ActionLog::where('action_type', 'ai_remedy_runs_deleted')->sole();
    expect($log->details['run_ids'])->toBe([$a->id, $b->id]);
});

test('operators cannot delete runs and do not see the selection controls', function () {
    $run = airCopilotRun($this->server);
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->delete(route('ai-remedy.runs.destroy'), ['ids' => [$run->id]])->assertForbidden();
    expect(AiRemedyRun::whereKey($run->id)->exists())->toBeTrue();

    $this->actingAs($operator)->get(route('ai-remedy.index'))->assertOk()->assertDontSee('ai-remedy-bulk-delete', false);
    $this->actingAs($this->admin)->get(route('ai-remedy.index'))->assertOk()->assertSee('ai-remedy-bulk-delete', false);
});

test('admins can hide runs from the log and unhide them from the Hidden tab', function () {
    $keep = airCopilotRun($this->server, ['root_cause' => 'Visible incident']);
    $noise = airCopilotRun($this->server, ['root_cause' => 'Noisy incident']);

    $this->actingAs($this->admin)->from(route('ai-remedy.index'))
        ->post(route('ai-remedy.runs.hide'), ['ids' => [$noise->id]])
        ->assertRedirect(route('ai-remedy.index'))
        ->assertSessionHas('status', '1 run hidden. See the Hidden tab to bring them back.');

    expect($noise->fresh()->hidden_at)->not->toBeNull();
    expect($noise->fresh()->hidden_by_user_id)->toBe($this->admin->id);

    $this->actingAs($this->admin)->get(route('ai-remedy.index'))
        ->assertOk()->assertSee('Visible incident')->assertDontSee('Noisy incident')->assertSee('Hidden (1)');
    $this->actingAs($this->admin)->get(route('ai-remedy.index', ['hidden' => 1]))
        ->assertOk()->assertSee('Noisy incident')->assertDontSee('Visible incident')->assertSee('Unhide selected');

    $this->actingAs($this->admin)->post(route('ai-remedy.runs.unhide'), ['ids' => [$noise->id]])->assertRedirect();
    expect($noise->fresh()->hidden_at)->toBeNull();
    expect(AiRemedyRun::count())->toBe(2);
});

test('operators cannot hide runs', function () {
    $run = airCopilotRun($this->server);
    $this->actingAs(User::factory()->operator()->create())
        ->post(route('ai-remedy.runs.hide'), ['ids' => [$run->id]])->assertForbidden();
    expect($run->fresh()->hidden_at)->toBeNull();
});

test('an admin can approve and run a held Auto-Heal fix that is not Tier 1', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server, ['actor' => 'autonomous', 'proposed_commands' => [AIR_TIER1_A, AIR_TIER2]]);

    $review = app(RunApprovalPolicy::class)->review($run, $this->admin);
    expect($review['can_execute'])->toBeTrue();

    $this->actingAs($this->admin)->postJson(route('ai-remedy.execute', $run), [
        'selected' => [['index' => 0, 'command' => AIR_TIER1_A], ['index' => 1, 'command' => AIR_TIER2]],
    ])->assertOk();

    expect($executed)->toBe([AIR_TIER1_A, AIR_TIER2])
        ->and($run->fresh()->status)->toBe(AiRemedyRun::STATUS_RESOLVED)
        ->and(ActionLog::sole()->details['approved_by_user_id'])->toBe($this->admin->id);
});

test('unattended Auto-Heal checks the commands it is about to run, not only the proposal', function () {
    $executed = [];
    airFakeSsh($executed);
    $run = airCopilotRun($this->server, ['actor' => 'autonomous', 'proposed_commands' => [AIR_TIER1_A]]);

    $result = app(RemedyExecutor::class)
        ->execute($run, ['sudo -u example wp cache flush --path=/var/www/guessed']);

    expect($result['ok'])->toBeFalse()
        ->and($executed)->toBe([])
        ->and($run->fresh()->error_message)->toContain('held for review')
        ->and($run->fresh()->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
});

test('held Auto-Heal runs appear under needs review and expire like Copilot runs', function () {
    $held = airCopilotRun($this->server, ['actor' => 'autonomous', 'started_at' => now()->subHours(25)]);
    $copilot = airCopilotRun($this->server, ['started_at' => now()->subHours(25)]);
    $manual = airCopilotRun($this->server, ['actor' => 'manual', 'started_at' => now()->subHours(25)]);

    $this->actingAs($this->admin)->get(route('ai-remedy.index', ['status' => 'needs_review']))
        ->assertOk()
        ->assertViewHas('needsReviewCount', 2)
        ->assertViewHas('runs', fn ($runs) => collect($runs->items())->pluck('id')->sort()->values()->all() === [$held->id, $copilot->id]);

    $this->artisan('clockwork:ai-remedy-expire-unreviewed')->assertSuccessful();

    expect($held->fresh()->status)->toBe(AiRemedyRun::STATUS_EXPIRED)
        ->and($copilot->fresh()->status)->toBe(AiRemedyRun::STATUS_EXPIRED)
        ->and($manual->fresh()->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
});

test('runs stuck executing after their worker died are failed by the reaper and can be deleted', function () {
    $stuck = airCopilotRun($this->server, ['status' => AiRemedyRun::STATUS_EXECUTING]);
    AiRemedyRun::query()->whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(AiRemedyRun::STALE_EXECUTING_MINUTES + 5)]);
    $live = airCopilotRun($this->server, ['status' => AiRemedyRun::STATUS_EXECUTING]);

    // Deletable straight away, even before the reaper has run.
    $other = airCopilotRun($this->server, ['status' => AiRemedyRun::STATUS_EXECUTING]);
    AiRemedyRun::query()->whereKey($other->id)->update(['updated_at' => now()->subHours(2)]);
    $this->actingAs($this->admin)
        ->delete(route('ai-remedy.runs.destroy'), ['ids' => [$other->id, $live->id]])
        ->assertSessionHas('status', '1 run deleted. 1 still executing was kept.');

    $this->artisan('clockwork:ai-remedy-expire-unreviewed')->assertSuccessful();

    expect($stuck->fresh()->status)->toBe(AiRemedyRun::STATUS_FAILED)
        ->and($stuck->fresh()->error_message)->toContain('never finished')
        ->and($live->fresh()->status)->toBe(AiRemedyRun::STATUS_EXECUTING);
});

test('operators see no AiRemedy settings links or diagnose button; admins do', function () {
    $operator = User::factory()->operator()->create();
    airCopilotRun($this->server);

    $this->actingAs($operator)->get(route('ai-remedy.index'))->assertOk()->assertDontSee(route('ai-remedy.settings'), false);
    $this->actingAs($operator)->get(route('ai-remedy.accuracy'))->assertOk()->assertDontSee(route('ai-remedy.settings'), false);
    $this->actingAs($operator)->get(route('servers.show', $this->server))->assertOk()->assertDontSee('Diagnose with AiRemedy');

    $this->actingAs($this->admin)->get(route('ai-remedy.index'))->assertOk()->assertSee(route('ai-remedy.settings'), false);
    $this->actingAs($this->admin)->get(route('servers.show', $this->server))->assertOk()->assertSee('Diagnose with AiRemedy');
});
