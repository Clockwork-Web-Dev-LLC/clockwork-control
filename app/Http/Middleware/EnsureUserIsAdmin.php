<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `admin` route middleware — the line between the two roles a signed-in
 * user can have (see App\Models\User::ROLE_*).
 *
 * ADMIN ONLY — anything that:
 *   - changes fleet or server configuration (settings pages, thresholds,
 *     monitoring intervals, ignore/inactive/auto-ban toggles, server tags,
 *     enrolling or archiving a site, module on/off);
 *   - changes security posture (Gatekeeper, Companion TLS verification,
 *     manual bans and unbans, allowlisting or acknowledging a security
 *     finding, site maintenance mode);
 *   - manages users, credentials, alert recipients or integrations (the
 *     allowlist, SSH and API credentials, Companion install and secret
 *     rotation, pulling DB credentials off a server, notification
 *     recipients and report-schedule recipients);
 *   - deletes records (servers, clients, tags, templates, schedules,
 *     permanent comment deletion);
 *   - runs a root-level action on a server (apt upgrades, reboots, fail2ban
 *     provisioning, restores, code snippets, AI remediation commands).
 *
 * OPERATOR (any active signed-in user) — viewing everything, plus routine
 * site-level work: plugin/theme/core updates, cache flushes, on-demand scans
 * and re-checks, contact-form tests, SSO login to a site, approving or
 * dismissing individual review-queue entries, generating and sending client
 * reports, work logs, notes, creating tags.
 *
 * When a new route does not clearly fit the operator list, put it behind
 * `admin`. tests/Feature/Security/RouteRoleBoundaryTest.php fails for any
 * state-changing route that is neither behind this middleware nor named in
 * that test's operator allow-list, so the choice is always a deliberate one.
 * Views hide the controls for admin-only routes behind
 * `auth()->user()?->isAdmin()`; this middleware is what actually enforces it.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isAdmin()) {
            abort(403, 'This action is limited to administrators.');
        }

        return $next($request);
    }
}
