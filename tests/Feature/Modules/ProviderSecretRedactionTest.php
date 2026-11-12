<?php

use App\Models\Site;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Modules\PageSpeedInsights\ChromeUxReportClient;
use Modules\PageSpeedInsights\PageSpeedInsightsClient;
use Modules\Slack\SlackCheck;

beforeEach(function () {
    Sleep::fake();
});

it('keeps the PSI key out of a stored connection error', function () {
    $key = 'test-psi-key-not-a-real-one';
    Http::fake(function (Request $request) {
        throw new ConnectionException('cURL error 28: Operation timed out for '.$request->url());
    });

    $result = (new PageSpeedInsightsClient(apiKey: $key))->scanSite(Site::factory()->make(['domain' => 'example.com']));

    expect($result->error)->not->toContain($key);
});

it('sends the PSI key in a header, not the URL', function () {
    $key = 'test-psi-key-not-a-real-one';
    Http::fake(['*' => Http::response(['error' => ['message' => 'quota']], 429)]);

    (new PageSpeedInsightsClient(apiKey: $key))->scanSite(Site::factory()->make(['domain' => 'example.com']));

    Http::assertSent(fn (Request $r) => ! str_contains($r->url(), $key) && $r->hasHeader('X-goog-api-key', $key));
});

it('sends the CrUX key in a header and does not retry the normal 404 "no data" answer', function () {
    $key = 'test-psi-key-not-a-real-one';
    Http::fake(['*' => Http::response(['error' => ['message' => 'not found']], 404)]);

    $result = (new ChromeUxReportClient(apiKey: $key))->queryRecord('example.com');

    expect($result['status'])->toBe('no_data');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => ! str_contains($r->url(), $key) && $r->hasHeader('X-goog-api-key', $key));
});

it('keeps the webhook URL out of the Slack diagnostic detail', function () {
    $webhook = 'https://chat.example.com/hooks/SECRETTOKENVALUE';
    config(['clockwork.slack.enabled' => true, 'clockwork.slack.webhook_url' => $webhook]);
    Http::fake(function (Request $request) {
        throw new ConnectionException('cURL error 6: Could not resolve host for '.$request->url());
    });

    $result = app(SlackCheck::class)->run();

    expect((string) $result->detail)->not->toContain('SECRETTOKENVALUE')
        ->and((string) $result->detail)->toContain('chat.example.com/[redacted]');
});
