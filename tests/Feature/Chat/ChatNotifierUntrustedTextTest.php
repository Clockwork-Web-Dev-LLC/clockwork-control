<?php

use App\Models\PluginUpdateJob;
use App\Models\Site;
use Illuminate\Support\Facades\Http;
use Modules\Mattermost\MattermostNotifier;
use Modules\Slack\SlackNotifier;

/*
| Text that comes from a monitored site (plugin names, error output, headers)
| must not be able to ping a channel, plant a disguised link or close a code
| block in the chat message.
*/

beforeEach(function () {
    config([
        'clockwork.mattermost.enabled' => true,
        'clockwork.mattermost.webhook_url' => 'https://chat.example.com/hooks/mm',
        'clockwork.slack.enabled' => true,
        'clockwork.slack.webhook_url' => 'https://hooks.slack.com/services/T000/B000/XXXX',
    ]);
    Http::fake(['*' => Http::response('ok', 200)]);
});

it('neutralises mentions, links and code fences in site-supplied values', function (string $notifierClass) {
    $site = Site::factory()->create(['domain' => 'untrusted.example.com']);
    $job = PluginUpdateJob::factory()->create([
        'site_id' => $site->id,
        'target_slug' => 'evil-plugin',
        'target_name' => '<!channel> Evil <https://phish.example.net|Update now> @here [click](https://phish.example.net)',
        'error' => "```\n@channel wp-cli died",
    ]);

    app($notifierClass)->pluginUpdateAutoIgnored($site, $job, 3);
    app($notifierClass)->siteWentDown($site, null, '<!here> @all timeout');
    app($notifierClass)->siteEnteredMaintenance($site, 503, 'down', '<!channel>');

    $decoded = collect(Http::recorded())->map(fn ($pair) => json_encode($pair[0]->data(), JSON_UNESCAPED_UNICODE))->implode("\n");

    expect($decoded)->not->toContain('<!channel>')
        ->and($decoded)->not->toContain('<!here>')
        ->and($decoded)->not->toContain('<https://phish.example.net|')
        ->and($decoded)->not->toContain('](https://phish')
        ->and($decoded)->not->toMatch('/@(channel|here|all)\b/')
        ->and($decoded)->not->toContain('```\n@');
})->with([MattermostNotifier::class, SlackNotifier::class]);

it('shows "never" for a backup relay that has never run', function () {
    app(MattermostNotifier::class)->backupRelayStale(5, null);

    Http::assertSent(function ($request) {
        $fields = collect($request['attachments'][0]['fields'] ?? [])->pluck('value', 'title');

        return $fields['Last run'] === 'never';
    });
});
