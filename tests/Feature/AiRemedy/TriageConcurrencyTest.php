<?php

use App\Models\AppSetting;
use App\Models\Server;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\AiRemedy\Models\AiRemedyRun;
use Modules\AiRemedy\Services\AiRemedyTriager;
use Modules\AiRemedy\Services\OpenRouterClient;
use Modules\AiRemedy\Services\RemedyExecutor;
use Modules\AiRemedy\Services\ServerTelemetryCollector;
use Modules\Core\ModuleStateResolver;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(ModuleStateResolver::class)->flush();
    $this->server = Server::factory()->create(['name' => 'web-02']);

    $this->mock(ServerTelemetryCollector::class, function ($mock) {
        $mock->shouldReceive('collect')->andReturn(['ok' => true, 'loadavg' => [9, 8, 7], 'cores' => 2, 'top_cpu' => []]);
    });
});

function airtFakeDiagnosis(int $times): void
{
    test()->mock(OpenRouterClient::class, function ($mock) use ($times) {
        $mock->shouldReceive('getApiKey')->andReturn('test-key');
        $mock->shouldReceive('getModel')->andReturn('anthropic/claude-sonnet-4.5');
        $mock->shouldReceive('diagnoseServerSpike')->times($times)->andReturn([
            'ok' => true, 'summary' => 's', 'root_cause' => 'r', 'is_fixable' => true, 'safety_tier' => 'tier_1_safe',
            'commands' => ['sudo systemctl reload nginx'], 'explanation' => '', 'unfixable_briefing' => null,
            'prompt_tokens' => 1, 'completion_tokens' => 1, 'cost_usd' => 0.0,
        ]);
    });
}

test('switching Auto-Heal off mid-sweep stops execution even though settings were cached', function () {
    app(Settings::class)->put('clockwork.ai_remedy.mode', AiRemedyTriager::MODE_AUTO_HEAL);
    // Another process (the settings page) switches to Watch; this process's
    // Settings singleton still holds the old value.
    AppSetting::query()->where('key', 'clockwork.ai_remedy.mode')->update(['value' => json_encode(AiRemedyTriager::MODE_WATCH)]);
    expect(app(Settings::class)->get('clockwork.ai_remedy.mode'))->toBe(AiRemedyTriager::MODE_AUTO_HEAL);

    airtFakeDiagnosis(1);
    $this->mock(RemedyExecutor::class)->shouldNotReceive('execute');

    $result = app(AiRemedyTriager::class)->triageServerSpike($this->server, 'High load');

    expect($result['ok'])->toBeTrue()
        ->and($result['run']->status)->toBe(AiRemedyRun::STATUS_ANALYZED);
});

test('Auto-Heal still executes when the stored mode is unchanged', function () {
    app(Settings::class)->put('clockwork.ai_remedy.mode', AiRemedyTriager::MODE_AUTO_HEAL);

    airtFakeDiagnosis(1);
    $this->mock(RemedyExecutor::class)->shouldReceive('execute')->once();

    app(AiRemedyTriager::class)->triageServerSpike($this->server, 'High load');
});

test('a server already being triaged by another sweep is not triaged twice', function () {
    airtFakeDiagnosis(0);
    $held = Cache::lock("ai-remedy:triage:server:{$this->server->id}", 900);
    expect($held->get())->toBeTrue();

    $result = app(AiRemedyTriager::class)->triageServerSpike($this->server, 'High load');

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toContain('already being triaged')
        ->and(AiRemedyRun::count())->toBe(0);

    $held->release();
});

test('the second of two back-to-back triages sees the first run inside its claim', function () {
    airtFakeDiagnosis(1);

    $triager = app(AiRemedyTriager::class);
    expect($triager->triageServerSpike($this->server, 'High load')['ok'])->toBeTrue()
        ->and($triager->triageServerSpike($this->server, 'High load')['ok'])->toBeFalse()
        ->and(AiRemedyRun::count())->toBe(1);
});

test('telemetry with invalid UTF-8 is scrubbed and stored on the run', function () {
    $this->mock(ServerTelemetryCollector::class, function ($mock) {
        $mock->shouldReceive('collect')->andReturn(['ok' => true, 'loadavg' => [9, 8, 7], 'recent_errors' => "bad \xff byte"]);
    });
    airtFakeDiagnosis(1);

    $result = app(AiRemedyTriager::class)->triageServerSpike($this->server, "rogue \xfe process");

    $run = AiRemedyRun::sole();
    expect($result['ok'])->toBeTrue()
        ->and(mb_check_encoding($run->telemetry_snapshot['recent_errors'], 'UTF-8'))->toBeTrue()
        ->and($run->telemetry_snapshot['recent_errors'])->toContain('byte')
        ->and(mb_check_encoding((string) $run->trigger_reason, 'UTF-8'))->toBeTrue();
});

test('a diagnosis that cannot be saved still records a failed run so the cooldown applies', function () {
    AiRemedyRun::creating(function (AiRemedyRun $run) {
        if ($run->telemetry_snapshot !== null) {
            throw new RuntimeException('simulated write failure');
        }
    });
    airtFakeDiagnosis(1);

    $triager = app(AiRemedyTriager::class);
    $triager->triageServerSpike($this->server, 'High load');
    $second = $triager->triageServerSpike($this->server, 'High load');

    $run = AiRemedyRun::sole();
    expect($run->status)->toBe(AiRemedyRun::STATUS_FAILED)
        ->and($run->error_message)->toContain('simulated write failure')
        ->and($second['error'])->toContain('cooldown');
});

test('long trigger reasons are trimmed to fit the column', function () {
    airtFakeDiagnosis(1);

    app(AiRemedyTriager::class)->triageServerSpike($this->server, 'Live SSH probe detected rogue process pegging CPU: '.str_repeat('a', 400));

    expect(mb_strlen((string) AiRemedyRun::sole()->trigger_reason))->toBeLessThanOrEqual(255);
});
