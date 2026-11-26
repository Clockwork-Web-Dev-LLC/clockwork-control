---
title: Request lifecycle
section: Architecture
order: 40
updated: 2026-11-25
author: Aaron Reimann
tags: [architecture, http, auth, middleware, linux]
tracks: [routes/web.php, routes/install.php, bootstrap/app.php, app/Http/Controllers/Auth/**, app/Http/Middleware/**, modules/*/routes/web.php]
---

What happens between a click in the browser and a Blade response. Mostly stock Laravel — the noteworthy bits are the auth gate, the admin/operator boundary, the installer gate, and the docs path-traversal guard.

## The path

```
Browser
  ↓
Cloudflare Tunnel (public hostname) → cloudflared → app server on 127.0.0.1
  ↓                                   (or Herd / php artisan serve on a laptop)
Laravel HTTP kernel
  ↓ web group: cookies (encrypted), session (encrypted), CSRF,
  ↓            + EnforceInstallerGate, EnsureUserIsActive,
  ↓              ScrubSecretsFromOldInput, SetSecurityHeaders
Route middleware: auth → active → (admin | admin.input:…)
  ↓
Controller method → Service / Model / external client
  ↓
Blade view → Response (security headers added on the way out)
```

## Where routes come from

All of it is wired in `bootstrap/app.php`:

- `routes/web.php` — core web routes (`withRouting(web: …)`).
- `routes/console.php` — commands and the scheduler.
- `routes/install.php` — the installer, loaded in the `then:` callback.
- `/up` — Laravel's health route.
- **Module routes** — each module's service provider calls `loadRoutesFrom(__DIR__.'/../routes/web.php')` from its **`boot()`** method, and only when the module is enabled (`$this->enabled()`). A disabled module's routes simply aren't registered, so its URLs 404.

`bootstrap/app.php` also trusts `X-Forwarded-*` from loopback only (that's where `cloudflared` connects from), registers the middleware aliases, appends the four custom `web` middleware above, and defines the `dontFlash` list of secret field names.

## Middleware aliases

| Alias | Class | What it does |
|---|---|---|
| `auth` | Laravel | Must be signed in. |
| `active` | `EnsureUserIsActive` | Re-checks `users.revoked_at` on every request and logs a revoked user out at once. Also appended to the whole `web` group. |
| `admin` | `EnsureUserIsAdmin` | 403 unless `users.role = admin`. Its docblock is the definition of the admin/operator boundary — see [Security model](/docs/architecture/security-model) ("Roles: the admin/operator boundary"). |
| `admin.input` | `EnsureUserIsAdminForInput` | `admin.input:<field>,<value>…` — admin only when the request's `<field>` is one of the listed values (e.g. permanent delete among routine comment-moderation actions). |

## The auth gate: core routes vs. module routes

Every core route except the auth flow sits inside one `Route::middleware(['auth', 'active'])->group(...)` in `routes/web.php`. Inside it, admin-only routes are either in a nested `Route::middleware('admin')->group(...)` or carry `->middleware('admin')` themselves.

```php
// routes/web.php
Route::get('/login', ...);                                    // public
Route::post('/login', ...)->middleware('throttle:5,1');       // public
Route::get('/auth/google/redirect', ...);                     // public, throttle:10,1
Route::get('/dev-login', DevLoginController::class);          // 404 unless local + flag + loopback

Route::middleware(['auth', 'active'])->group(function () {
    Route::middleware('admin')->group(function () {
        // /settings/users and friends
    });
    // every other core route; admin-only ones add ->middleware('admin')
});
```

Module route files wrap themselves the same way: `Route::middleware(['web', 'auth', 'active'])->group(...)`, with admin routes nested under `admin`. They must name `web` explicitly — `loadRoutesFrom()` doesn't add it — and `tests/Feature/Security/ModuleSecurityMiddlewareTest.php` fails if any module route lacks it. `tests/Feature/Security/RouteRoleBoundaryTest.php` fails for any state-changing route that is neither `admin` nor on its operator allow-list.

Deliberately public routes: login and the OAuth redirect/callback pairs, `/install/*` (until installed), `/reports/view/{token}` (ClientReports module, `throttle:60,1`), the `/terms`, `/privacy`, `/sms-opt-in` redirects, `/up`, and Laravel's signed-URL-only `/storage/{path}`.

## Login (local password & modular OAuth)

### Local password
1. `POST /login` (`throttle:5,1`) → `LoginController::login`.
2. Every failure — unknown email, revoked account, SSO-only account, wrong password — returns the same "Invalid email or password." A dummy hash check runs for unknown and password-less accounts so timing doesn't give the allowlist away. The real reason goes to `action_logs`.
3. On success: `Auth::login()`, `last_login_at = now()`, `session()->regenerate()`, `TYPE_LOGIN` logged, redirect to the intended URL (default `/`).

### OAuth
Google, GitHub and Microsoft each live in their own module (`AuthGoogle`, `AuthGitHub`, `AuthMicrosoft`) behind Socialite, and all hand off to `App\Services\Auth\OAuthLoginHandler::handle()` for the allowlist lookup and audit log. No auto-provisioning. A provider's button only appears once it's configured. `GOOGLE_HD` optionally pins the Google account picker (and the callback's `hd` claim) to one Workspace domain.

### `/dev-login`
Outside the auth group so you can skip the form on a laptop, but it 404s unless `APP_ENV=local`, `CLOCKWORK_DEV_LOGIN_ENABLED=true`, **and** the request is un-proxied loopback. `?redirect=` only accepts a same-origin path.

### `/install/*`
Outside the auth gate, guarded by `EnforceInstallerGate` instead: 404 once `storage/installed` exists, 503 (fail closed) when the sentinel is missing and the database is unreachable on an environment that looks installed, and a one-time token after `clockwork:installer:reopen`. See [Getting Started → Installation](/docs/getting-started/installation).

## Route-level constraints worth knowing

- **Tab-aware detail pages** — `/servers/{server}/{tab?}` and `/sites/{site}/{tab?}` use `whereIn('tab', [...])`, so other `/servers/{server}/*` routes still resolve.
- **Docs slug whitelist** — `/docs/{path}` uses `where('path', '[a-z0-9\-/]+')`. Together with `DocsManifest::normalizeSlug()` (rejects `..`) and a `realpath` prefix check, that's three layers against path traversal.
- **Bookmark redirects** — `/review` and `/blocked-ips` 301 to `/bans/queue` and `/bans/active`. Some mutation endpoints (`/blocked-ips/{blockedIp}/unban` etc.) keep their old paths.
- **Fresh-install redirect** — `RedirectToSetupIfFreshInstall` is on the dashboard route only and sends an install with zero servers and zero sites to the setup checklist.

## Controllers stay thin

Controllers validate, call a service, render a view or redirect. Anything non-trivial lives in `app/Services/*` or a module's `src/`. Malformed input gets a validation error, not a 500. There's no public JSON API; a few routes return JSON for AJAX (search, polls, estimates).

## Sessions and CSRF

- Sessions are database-backed after install (`SESSION_DRIVER=database`) and **encrypted** (`SESSION_ENCRYPT` defaults to `true`).
- Cookies are encrypted except the `cw_theme` preference cookie.
- CSRF is Laravel's stock check; every form has `@csrf`.

## Local dev

```bash
php artisan serve   # http://127.0.0.1:8000
```

Or Herd's `.test` resolution. Either works for OAuth callbacks as long as the provider's redirect URI matches. See [Getting Started → Local dev](/docs/getting-started/local-dev).

## Where to read next

- [Security model](/docs/architecture/security-model) — roles, encrypted columns, TLS, host-key pinning, HMAC.
- [System overview](/docs/architecture/system-overview) — the layers above the lifecycle.
