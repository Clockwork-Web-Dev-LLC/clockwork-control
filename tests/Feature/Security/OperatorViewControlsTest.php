<?php

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\BlockedIp;
use App\Models\NotificationRecipient;
use App\Models\Server;
use App\Models\Site;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\AiRemedy\Models\AiRemedyRun;
use Tests\Concerns\RendersAuthenticatedPages;

/*
 * Pages an operator can open must not offer them controls that only end in
 * a 403. Every form action, link, formaction, data-url and fetch() target on
 * the page is resolved against the route table; any that lands on a route
 * behind the `admin` middleware is reported.
 */

uses(RendersAuthenticatedPages::class);

/**
 * @return list<string> "METHOD uri [name]" for each admin-only target found
 */
function operatorViewAdminTargets(string $html): array
{
    $found = [];
    $base = rtrim((string) config('app.url'), '/');

    $check = function (string $url, array $methods) use (&$found, $base): void {
        $url = html_entity_decode($url, ENT_QUOTES);
        if ($url === '' || str_starts_with($url, '#') || str_starts_with($url, 'javascript:') || str_contains($url, '{{')) {
            return;
        }
        $path = parse_url($url, PHP_URL_PATH);
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($path) || ($host !== null && ! str_starts_with($url, $base))) {
            return;
        }
        foreach ($methods as $method) {
            try {
                $route = Route::getRoutes()->match(Request::create($path, $method));
            } catch (Throwable) {
                continue;
            }
            $middleware = $route->gatherMiddleware();
            if (in_array('admin', $middleware, true) || in_array(EnsureUserIsAdmin::class, $middleware, true)) {
                $found[] = "{$method} {$path} [".($route->getName() ?? '-').']';
            }
        }
    };

    // Forms: resolve the effective method from a _method field inside.
    preg_match_all('#<form\b([^>]*)>(.*?)</form>#is', $html, $forms, PREG_SET_ORDER);
    foreach ($forms as $form) {
        if (! preg_match('#\baction="([^"]*)"#i', $form[1], $action)) {
            continue;
        }
        // A settings form shown read-only: every control sits in a disabled
        // fieldset, so the operator sees the values but cannot submit.
        if (preg_match('#<fieldset\b[^>]*\bdisabled\b[^>]*data-admin-readonly#i', $form[2])) {
            continue;
        }
        $method = preg_match('#\bmethod="([^"]*)"#i', $form[1], $m) ? strtoupper($m[1]) : 'GET';
        if (preg_match('#name="_method"\s+value="([^"]+)"#i', $form[2], $spoof) || preg_match('#value="([^"]+)"\s+name="_method"#i', $form[2], $spoof)) {
            $method = strtoupper($spoof[1]);
        }
        $check($action[1], [$method]);
    }

    preg_match_all('#<a\b[^>]*\bhref="([^"]*)"#i', $html, $links);
    foreach ($links[1] as $href) {
        $check($href, ['GET']);
    }

    // Script-driven targets: the verb is not in the markup, so try them all.
    preg_match_all('#\b(?:formaction|data-url|data-[a-z-]*-url|[a-zA-Z]+Url)\s*[=:]\s*["\']([^"\']+)["\']#', $html, $attrs);
    preg_match_all('#fetch\(\s*[\'"`]([^\'"`$]+)#', $html, $fetches);
    foreach (array_merge($attrs[1], $fetches[1]) as $url) {
        // A trailing slash is a prefix the script completes at run time.
        if (str_ends_with($url, '/')) {
            continue;
        }
        $check($url, ['POST', 'PATCH', 'DELETE']);
    }

    return array_values(array_unique($found));
}

beforeEach(function () {
    $this->mockIssueCounterZero();
    $this->operator = User::factory()->operator()->create();
});

it('offers operators no admin-only controls on the pages they use', function () {
    config(['clockwork.slack.enabled' => true, 'clockwork.mattermost.enabled' => true]);
    $tag = Tag::create(['name' => 'Production', 'slug' => 'production', 'color' => '#336699']);
    $server = Server::factory()->create(['name' => 'web-1']);
    $server->tags()->attach($tag);
    $site = Site::factory()->spinupwp()->create([
        'server_id' => $server->id,
        'domain' => 'operator-view.example.com',
        'is_wordpress' => true,
        'companion_installed' => true,
        'companion_capabilities' => ['gatekeeper'],
        'care_plan_enabled' => true,
        'backup_relay_enabled' => true,
    ]);
    BlockedIp::factory()->create(['site_id' => $site->id, 'server_id' => $server->id, 'unbanned_at' => null]);
    NotificationRecipient::factory()->create();

    $pages = [
        route('dashboard'),
        route('sites.index'),
        route('downloads.index'),
        route('issues.index'),
        route('capacity.index'),
        route('capacity.settings'),
        route('monitoring.settings'),
        route('operations.server-updates.index'),
        route('updates.carePlan'),
        route('bans.queue'),
        route('bans.active'),
        route('security.admins'),
        route('settings.index'),
        route('settings.tags.index'),
        route('settings.notifications.index'),
        route('settings.ingest.index'),
        route('settings.care-plans.index'),
        route('settings.gatekeeper.index'),
        route('settings.security-scans.index'),
        route('settings.scheduled-jobs.index'),
        route('settings.wordpress-plugins.index'),
        route('settings.backup-relay.index'),
        route('settings.modules.index'),
        route('feedback.index'),
        route('clients.index'),
        route('client-reports.index'),
        route('client-reports.schedules.index'),
        route('client-reports.templates.index'),
        route('settings.slack.index'),
        route('settings.mattermost.index'),
    ];
    if (class_exists(AiRemedyRun::class)) {
        $aiRun = AiRemedyRun::create([
            'trigger_type' => 'server_spike', 'status' => 'analyzed', 'server_id' => $server->id,
            'actor' => 'interactive', 'model_used' => 'anthropic/claude-sonnet-4.5',
            'proposed_commands' => ['sudo systemctl reload nginx'], 'started_at' => now(),
        ]);
        $pages[] = route('ai-remedy.index');
        $pages[] = route('ai-remedy.index', ['hidden' => 1]);
        $pages[] = route('ai-remedy.accuracy');
        $pages[] = route('ai-remedy.show', $aiRun);
    }
    foreach (['sites', 'settings', 'updates', 'bans'] as $tab) {
        $pages[] = route('servers.show', ['server' => $server, 'tab' => $tab]);
    }
    foreach (['overview', 'settings', 'security', 'bans'] as $tab) {
        $pages[] = route('sites.show', ['site' => $site, 'tab' => $tab]);
    }

    $problems = [];
    foreach ($pages as $page) {
        $response = $this->actingAs($this->operator)->get($page);
        if ($response->status() !== 200) {
            $problems[] = "{$page} returned {$response->status()}";

            continue;
        }
        foreach (operatorViewAdminTargets((string) $response->getContent()) as $target) {
            $problems[] = "{$page} -> {$target}";
        }
    }

    expect($problems)->toBe([]);
});
