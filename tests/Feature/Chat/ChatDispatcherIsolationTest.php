<?php

use App\Models\Site;
use App\Services\Chat\ChatNotifier;
use App\Services\Chat\ChatNotifierDispatcher;
use Illuminate\Support\Facades\Http;
use Modules\AiRemedy\Models\AiRemedyRun;
use Modules\Mattermost\MattermostNotifier;

it('keeps notifying the remaining channels when one channel throws', function () {
    $broken = Mockery::mock(ChatNotifier::class);
    $broken->shouldReceive('send')->andThrow(new RuntimeException('bad payload'));
    $working = Mockery::mock(ChatNotifier::class);
    $working->shouldReceive('send')->once()->andReturn(true);

    $dispatcher = new ChatNotifierDispatcher([$broken, $working]);

    expect($dispatcher->send('hello'))->toBeTrue();
});

it('reports an AiRemedy run that targets a site with no server', function () {
    config(['clockwork.mattermost.enabled' => true, 'clockwork.mattermost.webhook_url' => 'https://chat.example.com/hooks/mm']);
    Http::fake(['*' => Http::response('ok', 200)]);
    $site = Site::factory()->pressable()->create(['domain' => 'serverless.example.com']);
    $run = AiRemedyRun::create([
        'trigger_type' => 'manual',
        'status' => AiRemedyRun::STATUS_RESOLVED,
        'site_id' => $site->id,
        'server_id' => null,
    ]);

    expect(app(MattermostNotifier::class)->aiRemedyExecuted($run->fresh()))->toBeTrue();
    Http::assertSent(fn ($r) => str_contains($r['text'], 'serverless.example.com'));
});
