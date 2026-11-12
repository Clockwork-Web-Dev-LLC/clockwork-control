<?php

use App\Models\Site;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\ClientSlack\ClientSlackNotifier;

function clientSlackSite(string $url): Site
{
    return Site::factory()->create([
        'companion_snapshot' => ['client_notifications' => ['slack_webhook_url' => $url]],
    ]);
}

it('posts to Slack workflow and trigger webhook URLs, not only /services/', function (string $path) {
    Http::fake(['hooks.slack.com/*' => Http::response('ok', 200)]);

    $sent = (new ClientSlackNotifier)->contactFormTestRecovered(clientSlackSite("https://hooks.slack.com/{$path}"));

    expect($sent)->toBeTrue();
    Http::assertSent(fn ($r) => str_starts_with($r->url(), "https://hooks.slack.com/{$path}"));
})->with([
    'incoming webhook' => 'services/T0000/B0000/abc',
    'workflow webhook' => 'workflows/T0000/A0000/123/abc',
    'workflow trigger' => 'triggers/T0000/123/abc',
]);

it('logs a rejected webhook URL instead of dropping it silently', function () {
    Http::fake();
    Log::spy();

    $sent = (new ClientSlackNotifier)->contactFormTestRecovered(clientSlackSite('https://evil.example.com/hooks/abc'));

    expect($sent)->toBeFalse();
    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->withArgs(fn ($m, $ctx) => str_contains($m, 'rejected') && $ctx['host'] === 'evil.example.com');
});
