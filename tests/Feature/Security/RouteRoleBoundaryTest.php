<?php

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * The admin/operator boundary is documented on App\Http\Middleware\EnsureUserIsAdmin.
 * These tests make it impossible to add a state-changing route without
 * deciding which side of that boundary it is on: a new POST/PUT/PATCH/DELETE
 * route is either behind `admin` or named in one of the lists below.
 */

/**
 * State-changing routes any active signed-in user (operator) may call.
 * Adding a route here is a statement that it is routine site-level work.
 *
 * @return list<string>
 */
function roleBoundaryOperatorRoutes(): array
{
    return [
        // Own session and preferences.
        'logout',
        'settings.appearance.update',

        // On-demand refreshes, scans and re-checks. Same work the scheduler
        // does, started early; none of them changes configuration.
        'servers.refreshFromSpinupWp',
        'servers.refreshFromGridPane',
        'servers.refreshFromTurnkeyWp',
        'servers.recheck-health',
        'servers.reboot.probe',
        'issues.poll-servers',
        'monitoring.refresh',
        'security.scans.run',
        'operations.server-updates.refresh',
        'operations.system-updates.refresh',
        'sites.cert.recheck',
        'sites.uptime.recheck',
        'sites.domain.recheck',
        'sites.seo.preflight',
        'sites.companion.push-update',
        'sites.companion.refresh-snapshot',
        'sites.wp-plugins.refresh',
        'sites.backup-relay.run-now',
        'settings.ingest.runNow',
        'settings.security-scans.runNow',
        'settings.modules.refresh',
        'settings.updates.check',
        'email-auth.scan',
        'email-auth.scan-all',
        'email-auth.selectors',

        // Review queue: one entry at a time. Bulk approve/dismiss and the
        // auto-approve switch are admin-only.
        'review-queue.approve',
        'review-queue.dismiss',

        // Plugin / theme / core updates and cache flushes.
        'updates.bulkUpdate',
        'updates.bulkIgnore',
        'updates.bulkUnignore',
        'sites.companion.plugin-update',
        'sites.auto-updates.toggle',
        'sites.cache.purge',
        'sites.pressable.flush-object-cache',

        // SSO login to a client site.
        'sites.companion.sso',

        // Per-site notes, work logs, record-keeping and page layout.
        'sites.notes.update',
        'sites.work-logs.store',
        'sites.work-logs.update',
        'sites.work-logs.destroy',
        'sites.cert.update',
        'sites.uptime-keyword.update',
        'sites.uptime-body-check.toggle',
        'sites.layout.update',
        'sites.settings-layout.update',
        'monitoring.sites.classify-outage',
        'monitoring.events.classify',
        'ai-remedy.verdict',

        // Contact-form tests.
        'sites.forms.store',
        'sites.forms.update',
        'sites.forms.destroy',
        'sites.forms.test-now',

        // Client records (delete is admin-only) and client reports.
        'clients.store',
        'clients.update',
        'clients.assign-site',
        'clients.unassign-site',
        'client-reports.generate',
        'client-reports.recompile',
        'client-reports.recompile-many',
        'client-reports.send',
        'client-reports.send-many',
        'client-reports.send-test',
        'client-reports.malware-reviewed',
        'client-reports.templates.store',
        'client-reports.templates.update',
        'client-reports.schedules.quick',
        'client-reports.schedules.quick-all',
        'client-reports.schedules.toggle',
        'client-reports.schedules.send-now',
        // Google data for a site's report: queueing a sync or a property-list
        // refresh reads from Google and deletes nothing. Saving the properties
        // (it can purge stored history) is admin-only.
        'client-reports.sites.google-data.sync',
        'client-reports.sites.google-data.refresh',
        'sites.email-vuln-report',
        'email-auth.notify.preview',
        'email-auth.notify.send',

        // Tags: creating one is harmless. Renaming, deleting and assigning
        // are admin-only because the `staging` tag takes a server out of
        // monitoring.
        'settings.tags.store',

        // Comment moderation. The route carries `admin.input:action,delete`,
        // so permanent deletion still needs an admin.
        'sites.comments.moderate',

        // SEO client work (modules/Seo). Paid DataForSEO calls go through
        // BudgetGuard: feature cap, total cap and a per-person allowance.
        // Adding a client (it can create a site), changing a profile's Google
        // properties (it can purge stored data) and deleting a tracked
        // keyword's history are admin-only.
        'seo.sites.properties.refresh',
        'seo.sites.sync',
        'seo.sites.ai-impressions.store',
        'seo.sites.keyword-map.import',
        'seo.sites.keyword-map.version',
        'seo.sites.keyword-map.fill',
        'seo.sites.keyword-map.rows.store',
        'seo.sites.keyword-map.rows.update',
        'seo.sites.keywords.lookup',
        'seo.sites.keywords.buy',
        'seo.sites.keywords.ideas',
        'seo.sites.ai-visibility.store',
        'seo.sites.ai-visibility.toggle',
        'seo.sites.backlinks.buy',
        'seo.sites.site-audit.run',
        'seo.sites.page-audit.run',
        'seo.sites.research.buy',
        'seo.sites.rankings.store',
        'seo.sites.rankings.toggle',
        'seo.sites.competitors',

        // Claude access: anyone may disconnect their own Claude; the
        // controller refuses anyone else's unless the actor is an admin.
        'settings.claude-access.revoke',

        // Feedback notes. The controller freezes a reviewed item for
        // non-admins and only lets a non-admin delete their own open note.
        'feedback.store',
        'feedback.update',
        'feedback.comments.store',
        'feedback.destroy',
    ];
}

/**
 * State-changing routes this test does not judge because their route file
 * belongs to a module that sets its own gating. Listed so they are visible.
 *
 * @return list<string>
 */
function roleBoundaryExternallyOwnedRoutes(): array
{
    // Exploit Shield's unban, toggle-ban and scan routes are admin-only now
    // and are judged like every other route.
    return [];
}

/**
 * Routes reachable without a signed-in user: the login flow, the installer
 * (guarded by EnforceInstallerGate), public redirects and framework routes.
 *
 * @return list<string>
 */
function roleBoundaryPublicRoutes(): array
{
    return [
        'login.attempt',
        'uri:terms',
        'uri:privacy',
        'uri:sms-opt-in',
        'install.database.test',
        'install.database.save',
        'install.app.save',
        'install.mail.test',
        'install.mail.save',
        'install.mail.skip',
        'install.google.save',
        'install.google.skip',
        'install.admin.save',
        'install.hosting.save',
        'install.hosting.skip',
        'install.vps.save',
        'install.vps.skip',
        'install.unlock',
        'install.run',
        // Laravel's signed-URL upload endpoint for the local disk.
        'storage.local.upload',
    ];
}

/**
 * GET routes whose name or path suggests a download or a secret, and that
 * operators may nevertheless call.
 *
 * @return list<string>
 */
function roleBoundaryOperatorSensitiveGetRoutes(): array
{
    return [
        // A client's keyword map as CSV: client SEO data, no secrets.
        'seo.sites.keyword-map.download',
        // Plugin packages: the same zips anyone installs; no fleet secrets.
        'downloads.index',
        'companion.download',
        'renegade.download',
        // The compiled feedback prompt is text every signed-in user can
        // already read on the feedback page.
        'feedback.prompt.download',
        // Listings only. Presigned archive links are stripped for non-admins
        // and the download itself is `settings.backup-relay.download` (admin).
        'sites.backups.history',
        'settings.backup-relay.index',
        'settings.backup-relay.archives',
        // Token-addressed public report page (and its PDF download) and the OAuth/installer flows.
        'client-reports.public',
        'client-reports.public-pdf',
        'install.database',
        // Framework: signed-URL file serving for the local disk.
        'storage.local',
    ];
}

function roleBoundaryRouteKey(RoutingRoute $route): string
{
    return $route->getName() ?? 'uri:'.$route->uri();
}

function roleBoundaryIsAdminOnly(RoutingRoute $route): bool
{
    $middleware = $route->gatherMiddleware();

    return in_array('admin', $middleware, true) || in_array(EnsureUserIsAdmin::class, $middleware, true);
}

it('puts every state-changing route behind admin or on the operator allow-list', function () {
    $allowed = array_merge(
        roleBoundaryOperatorRoutes(),
        roleBoundaryExternallyOwnedRoutes(),
        roleBoundaryPublicRoutes(),
    );

    $undecided = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
            continue;
        }
        if (roleBoundaryIsAdminOnly($route)) {
            continue;
        }
        $key = roleBoundaryRouteKey($route);
        if (! in_array($key, $allowed, true)) {
            $undecided[] = implode('|', $route->methods()).' '.$route->uri().' ['.$key.']';
        }
    }

    expect($undecided)->toBe([], "These routes change state but are neither behind the `admin` middleware nor on the operator allow-list in this test. Decide which (see EnsureUserIsAdmin):\n".implode("\n", $undecided));
});

it('puts every download or secret-bearing GET route behind admin or on the allow-list', function () {
    $allowed = roleBoundaryOperatorSensitiveGetRoutes();

    $undecided = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true) || roleBoundaryIsAdminOnly($route)) {
            continue;
        }
        $key = roleBoundaryRouteKey($route);
        $haystack = strtolower($key.' '.$route->uri());
        if (preg_match('/download|export|backup|dump|credential|secret|token|password|restore|\.(?:zip|sql|csv|gz)\b/', $haystack) !== 1) {
            continue;
        }
        if (! in_array($key, $allowed, true)) {
            $undecided[] = $route->uri().' ['.$key.']';
        }
    }

    expect($undecided)->toBe([], "These GET routes look like downloads or secret-bearing pages but are neither behind `admin` nor on the allow-list in this test:\n".implode("\n", $undecided));
});

it('keeps the allow-lists free of stale or contradictory entries', function () {
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $routes[roleBoundaryRouteKey($route)] = $route;
    }

    $lists = array_merge(
        roleBoundaryOperatorRoutes(),
        roleBoundaryPublicRoutes(),
        roleBoundaryOperatorSensitiveGetRoutes(),
    );

    $missing = array_values(array_filter($lists, fn (string $key) => ! isset($routes[$key])));
    expect($missing)->toBe([], 'Allow-listed routes that no longer exist: '.implode(', ', $missing));

    // An allow-listed route that is also behind `admin` means the list no
    // longer says what the app does.
    $contradictory = array_values(array_filter($lists, fn (string $key) => roleBoundaryIsAdminOnly($routes[$key])));
    expect($contradictory)->toBe([], 'Allow-listed routes that are behind admin: '.implode(', ', $contradictory));

    expect(array_values(array_diff_key($lists, array_unique($lists))))->toBe([]);
});

it('keeps the routes this boundary was drawn around behind admin', function (string $name) {
    $route = Route::getRoutes()->getByName($name);

    expect($route)->not->toBeNull("Route {$name} is missing");
    expect(roleBoundaryIsAdminOnly($route))->toBeTrue("Route {$name} must be admin-only");
})->with([
    // Root-level actions on a server.
    'servers.update.queue', 'servers.update.cancel', 'servers.reboot', 'servers.reboot.cancel',
    'operations.server-updates.queueBulk', 'operations.system-updates.queueBulk',
    'servers.provision.fail2ban', 'servers.test', 'snippets.execute',
    // Bans and ban policy.
    'servers.ban', 'servers.toggleIgnore', 'servers.toggleAutoBanLlar', 'servers.toggleAutoBanWordfence',
    'review-queue.toggleAutoApprove', 'review-queue.bulkApprove', 'review-queue.bulkDismiss',
    'blocked-ips.unban', 'sites.bans.unban', 'sites.bans.unban-all',
    'settings.exploit-shield.unban', 'settings.exploit-shield.toggle-ban', 'settings.exploit-shield.scan',
    // Credentials and Companion trust.
    'sites.companion.install', 'sites.contact-form.install-companion', 'sites.contact-form.rotate-secret',
    'sites.fetch-db-creds', 'issues.fetch-all-db-creds', 'sites.store', 'sites.gatekeeper.update', 'sites.gatekeeper.push',
    // Fleet configuration.
    'capacity.settings.update', 'capacity.site-metrics.toggle', 'monitoring.settings.update', 'updates.settings.update',
    'issues.category-level.update', 'issues.category-levels.update', 'issues.category-levels.reset',
    'sites.archive', 'sites.unarchive', 'issues.orphans.destroy', 'sites.backup-relay.update',
    'sites.care-plan', 'sites.care-plan.clear-override',
    'sites.uptime-monitoring.toggle', 'sites.uptime-ignore.toggle', 'sites.inactive.toggle',
    'servers.tags.sync', 'settings.tags.update', 'settings.tags.destroy',
    // Suppressing findings.
    'issues.ignore', 'issues.unignore', 'security.admins.ignore', 'security.admins.unignore',
    'security.scans.allowlist.add', 'security.scans.allowlist.remove', 'email-auth.ignore',
    // Alert recipients.
    'settings.notifications.recipients.store', 'settings.notifications.recipients.update',
    'settings.notifications.recipients.destroy', 'settings.notifications.recipients.test',
    'settings.notifications.windows.store', 'settings.notifications.windows.update', 'settings.notifications.windows.destroy',
    'sites.notifications.sync', 'sites.notifications.store',
    // Modules.
    'clients.destroy', 'email-auth.destroy', 'sites.comments.cleanup', 'sites.maintenance-mode.update',
    'client-reports.templates.destroy', 'client-reports.schedules.store', 'client-reports.schedules.update',
    'client-reports.schedules.destroy', 'client-reports.schedules.approval',
    'feedback.approve', 'feedback.prompt.mark-in-progress', 'feedback.prompt.mark-resolved',
]);

it('rate-limits the alert test-send', function () {
    $route = Route::getRoutes()->getByName('settings.notifications.recipients.test');

    expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue();
});

it('turns an operator away from admin-only actions and lets an admin through', function () {
    mockIssueCounterZero();
    $server = Server::factory()->create(['is_ignored' => false]);
    $site = Site::factory()->create(['server_id' => $server->id]);
    $operator = User::factory()->operator()->create();

    $this->actingAs($operator)->post(route('servers.toggleIgnore', $server))->assertForbidden();
    $this->actingAs($operator)->post(route('servers.reboot', $server))->assertForbidden();
    $this->actingAs($operator)->post(route('sites.archive', $site), ['confirm_domain' => $site->domain])->assertForbidden();
    $this->actingAs($operator)->patch(route('monitoring.settings.update'), [])->assertForbidden();
    $this->actingAs($operator)->get(route('sites.create'))->assertForbidden();

    expect($server->fresh()->is_ignored)->toBeFalse();
    expect($site->fresh()->archived_at)->toBeNull();

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('servers.toggleIgnore', $server))
        ->assertRedirect();
    expect($server->fresh()->is_ignored)->toBeTrue();
});

it('requires an admin only for the permanent comment delete action', function () {
    $site = Site::factory()->create(['companion_installed' => false]);
    $operator = User::factory()->operator()->create();

    // Routine moderation passes the gate (the controller then reports that
    // Companion is missing); permanent deletion is stopped before it.
    $this->actingAs($operator)
        ->post(route('sites.comments.moderate', $site), ['comment_ids' => [1], 'action' => 'spam'])
        ->assertRedirect();

    $this->actingAs($operator)
        ->post(route('sites.comments.moderate', $site), ['comment_ids' => [1], 'action' => 'delete'])
        ->assertForbidden();

    $this->actingAs(User::factory()->admin()->create())
        ->post(route('sites.comments.moderate', $site), ['comment_ids' => [1], 'action' => 'delete'])
        ->assertRedirect();
});
