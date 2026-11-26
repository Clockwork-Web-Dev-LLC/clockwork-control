---
title: Companion plugin
section: Architecture
order: 60
updated: 2026-11-25
author: Aaron Reimann
tags: [architecture, companion, wordpress, plugin, pressable, standalone, backups]
tracks: [app/Services/Companion/**, modules/Pressable/src/**, app/Http/Controllers/CompanionDownloadController.php, app/Console/Commands/CompanionTlsCheck.php, app/Console/Commands/RefreshCompanionSnapshot.php, app/Console/Commands/PushCompanionBackupsReport.php, config/clockwork.php, routes/console.php]
---

Clockwork Companion is a regular WordPress plugin (in `wp-content/plugins/clockwork-companion/`, with its own top-level **Clockwork** admin menu) that lives inside every monitored WP site. It does two jobs: it gives Clockwork Control signed REST endpoints to call (faster and cleaner than SSH+SQL), and it gives the *client* a wp-admin window into what Clockwork Control sees on their behalf.

The plugin source is its own repository (`clockwork-companion`); Control looks for a local checkout at `CLOCKWORK_COMPANION_LOCAL_PATH` (default `~/Projects/clockwork-companion`) and otherwise uses the published GitHub release. This page covers what it is, why it exists, and how it talks to Clockwork Control.

## Why it exists

Pre-Companion, Clockwork Control pulled WP data the only way available: SSH into the server, `mysql` to the DB, parse the result. That works, but it's intrusive and slow, and it's invisible to the client. Companion inverts the relationship:

- **For Clockwork Control** — signed REST calls instead of SSH+SQL. Faster, cleaner attribution, less intrusive.
- **For clients & site administrators** — a top-level **Clockwork** sidebar menu (or its white-labeled name) visible to all users with `manage_options`. Shows what we monitor on their behalf (Activity, Uptime, Security, 2FA, Performance, Forms, Backups, and Advanced). Hosting-tier clients see what's running and what care plan would add. Care-plan clients see real data. Sensitive agency tools (such as the LLAR Unlock Hub and Advanced infrastructure knobs) remain strictly isolated and gated.

The two paths coexist. Where Companion is installed, we prefer signed REST. Where it isn't, the SSH+SQL fallbacks still run. Capability advertisement (`sites.companion_capabilities`) gates which call path is taken per feature.

## Where it lives

Every install path ends in the same place: a standard plugin at `wp-content/plugins/clockwork-companion/`, activated with wp-cli (`plugin activate clockwork-companion`). Older versions were pushed as a must-use plugin under `wp-content/mu-plugins/`; the SSH and Pressable installers now delete any legacy `mu-plugins/clockwork-companion*` copy (and any Renegade copy) during the swap, so you shouldn't find one on a site that's been reinstalled since.

```
wp-content/plugins/clockwork-companion/
  clockwork-companion.php       ← plugin entry
  src/
  assets/
  LICENSE, README.md, CHANGELOG.md
```

That's the whole release allow-list (`CompanionTarballBuilder::COMPANION_RELEASE_ENTRIES`): a deploy from a developer checkout no longer ships `tests/`, `bin/`, `.github/`, composer files or stray notes into a web-reachable directory. Symlinks and macOS metadata files are skipped.

### Variants: Companion vs Renegade

Clockwork Control supports two distinct plugin variants (tracked per-site in `sites.companion_variant`):
- **`companion`**: the agency's own distribution (repo `clockwork-companion`), REST route `/wp-json/clockwork/v1/`, supports internal operations including arbitrary code execution for recovery (`CodeSnippetRoute`).
- **`renegade`**: the public open-source distribution (repo `clockwork-renegade`), GPL-2.0-or-later, REST route `/wp-json/clockwork-renegade/v1/`. Built to WordPress.org guidelines: no arbitrary code execution / remote `eval()`, **updates from GitHub Releases** (an `Update URI` header plus its own `SelfUpdater`, which only accepts `https://github.com/<repo>/releases/download/` packages and verifies the release sha256), full affirmative consent pairing screen, and complete cleanup on uninstall. See [Clockwork Renegade](/docs/features/clockwork-renegade) for full details.

## Install path

Four installation paths share common secret management:

### 1. Standalone / Unmanaged Hosts (WP Engine, Kinsta, Custom) — Direct ZIP Upload

For sites hosted on platforms where Clockwork Control does not have server-level API keys or SSH access:
1. **Download Compiled ZIP Package**: Operators download the pre-packaged plugin directly from Clockwork Control via `/companion/download` (`CompanionDownloadController::downloadZip()`).
2. **Standard WordPress Install**: Upload and activate `clockwork-companion.zip` via standard WP Admin (`Plugins -> Add New -> Upload Plugin`).
3. **One-Click 256-Bit Connection Key Pairing**: Navigate to **Clockwork → Connection** (`admin.php?page=clockwork-connection`) in WP Admin (both variants; Companion reveals the key on demand to agency users only), and click **Copy Connection Key**. This key encodes the site URL and a 256-bit cryptographically secure secret (`random_bytes(32)`).
4. **Enroll in Clockwork Control**: On Clockwork Control's **Sites** page, click **+ Add Site**, paste the base64 Connection Key, and confirm. Clockwork Control decodes the URL, variant, and 256-bit HMAC secret, verifies `/health` connectivity, and enrolls the site under the `custom` provider. Validation errors never flash the secret or Connection Key back into the session or the form. Zip generation failures on `/companion/download` return a generic 500 — the builder exception stays in logs.

### 2. SpinupWP — SSH

`App\Services\Companion\CompanionInstaller::installOrUpdate($site)`:

1. Acquire a tarball via `CompanionTarballBuilder` (see "Source modes" below).
2. Push it base64-encoded over SSH to `/tmp`, then — **as the site's own system user** — extract it into a per-run stage directory (`wp-content/plugins/.clockwork-stage-<random>`), swap it into `wp-content/plugins/clockwork-companion`, remove any legacy mu-plugins copy, and `wp plugin activate` it. Failure mid-extract leaves the previous version intact; a fresh stage name per run means two runs can't delete each other's stage.
3. Only one install runs per site at a time (a per-site lock), so a fleet deploy and a manual reinstall can't interleave.
4. Push the per-site HMAC secret with `wp db query` — **the SQL travels on stdin**, never on a command line — then `wp cache flush` best-effort.
5. Probe `/health` to confirm the plugin loaded; record `companion_installed`, `companion_version`, `companion_last_seen_at`.

### 3. Pressable — async command API

Pressable has no SSH. `Modules\Pressable\PressableCompanionInstaller` reaches the same end state over `PressableCommandRunner` (see [Integrations → Pressable](/docs/integrations/pressable) for how that turns Pressable's fire-and-forget command API into something synchronous):

1. Acquire the tarball via the same `CompanionTarballBuilder`.
2. **Order-independent chunked upload** — Pressable gives no ordering guarantee between queued commands, so the tarball is split into 45,000-byte chunks (below Pressable's ~50,000-byte serialized-command limit), written as zero-padded part files, then reassembled with a glob `cat`. Reassembly is gated on a sha256 comparison against the locally-computed hash, retried while the command queue drains.
3. **Bootstrap-then-rotate secret** — every Pressable command is logged verbatim in their control panel for ~30 days, so the long-lived HMAC secret never transits that channel. A throwaway bootstrap secret goes through the logged command, `/health` verifies the plugin loaded, then `rotateSecret()` replaces it with the real secret over authenticated HTTPS. Rotation failure downgrades to a loud warning, not a failed install.
4. **Edge-cache purge before the health probe** — `PressableClient::purgeEdgeCache()` runs unconditionally right before every `/health` call during install. Without it, a stale cached 404 from an earlier check (e.g. a manual pre-install probe) can mask a real pass even after the backend has the route.

The same problem shows up **after** install too, not just during it: Pressable's edge cache serves a stale cached GET response indefinitely once a URL has been hit once, and every subsequent read through that URL — `/health`, `/detect`, `/snapshot` — can keep returning what it returned the first time. Without purging, a site can show a plugin's pre-update version for an already-completed upgrade until the edge cache is cleared. `clockwork:refresh-companion-capabilities`, `clockwork:refresh-companion-snapshot`, and `clockwork:companion-canary-deploy`'s post-install verification step all purge edge cache (best-effort — a purge failure doesn't block the refresh) before reading, for exactly this reason. SpinupWP has no equivalent layer, so none of this applies there.
5. Docroot is fixed at `/srv/htdocs`. Staging happens under `mu-plugins/.cw-stage-<nonce>/` (docroot persistence across queued commands is proven; `/tmp`'s is not), but the final swap lands in `wp-content/plugins/clockwork-companion/` and activates it, same as SSH.
6. A bootstrap-secret write that timed out is reconciled (`CLOCKWORK_PRESSABLE_SECRET_RECONCILE_ATTEMPTS` × `CLOCKWORK_PRESSABLE_SECRET_RECONCILE_INTERVAL` seconds) rather than assumed lost, and the rotated secret is confirmed with the site before the install counts.

Driven by `clockwork:install-companion-pressable --site=...` (repeatable, honors the same policy denylist as the SSH path; `--force` overrides). No fleet-wide flag yet — deliberately, until the transport has more real-world runs behind it.

### Deployment policy denylist

Some domains must **never** receive Companion regardless of care-plan or enrollment state — government / compliance-restricted sites where installing a custom plugin isn't permitted. The canonical example is `stateschools.example` (a state department of education (illustrative — genericized)).

`App\Support\CompanionExclusion` enforces this, backed by the `companion.excluded_domain_suffixes` setting so the list is editable without a code change. A suffix matches the exact domain **or any subdomain**: `stateschools.example` excludes `stateschools.example`, `community.stateschools.example`, and `www.careerpipeline.stateschools.example` alike. Every deploy path runs candidates through it:

- `clockwork:install-companion` — all paths, **including a single `--site`**, so a stray command can't hit an excluded domain. `--force` overrides, deliberately.
- `clockwork:companion-fleet-deploy` — excluded domains are always skipped; there's no override flag here. For a deliberate one-off, use `install-companion --site=X --force`.

Before this existed the exclusion lived only in team memory — nothing stopped someone running `install-companion --all-enabled`. If a new domain needs excluding, add its suffix to the setting; don't rely on remembering.

### Source modes

`CompanionTarballBuilder::acquire()` picks the first that applies. They shift the trust boundary:

- **`dist_url`** (`CLOCKWORK_COMPANION_DIST_URL` set) — fetch a hosted tarball and verify it against `CLOCKWORK_COMPANION_DIST_SHA256` (required with a dist URL). Build one with `clockwork:build-companion-tarball`.
- **`local_path`** (a checkout exists at `CLOCKWORK_COMPANION_LOCAL_PATH`) — tar the release allow-list from that checkout. Convenient for development, but a compromised workstation ships its code to every site on the next install.
- **`release_zip_url`** (no checkout — the normal case on a self-hosted install) — download the GitHub release zip (`CLOCKWORK_COMPANION_RELEASE_ZIP_URL`, defaults to the latest release) and **verify it before anything is built from it**: against a pinned `CLOCKWORK_COMPANION_RELEASE_ZIP_SHA256` if you set one (the only check that survives a replaced release), otherwise against the release's published `<zip>.sha256` sidecar. With neither, the deploy fails closed unless you set `CLOCKWORK_RELEASE_ZIP_REQUIRE_CHECKSUM=false`. Renegade works the same way with `CLOCKWORK_RENEGADE_RELEASE_ZIP_URL` / `CLOCKWORK_RENEGADE_RELEASE_ZIP_SHA256` and its own allow-list.

## Auth — HMAC-SHA256 with a 5-minute replay window

Per-site shared secret, 32 random bytes (64 hex characters — a rotated secret in any other shape is refused). Generated Laravel-side at install, pushed to WP's `wp_options`, mirrored encrypted into `sites.companion_secret`. Full details on [Security model](/docs/architecture/security-model) — including the `wp-config.php` constant alternative, the failure rate limit, and the audit log.

Every Companion request includes:

- `X-Clockwork-Signature` — hex SHA-256 HMAC of `METHOD\nPATH\nTIMESTAMP\nBODY`
- `X-Clockwork-Timestamp` — unix seconds
- `X-Clockwork-Signature-V2` — only when the request has query params: the same HMAC with `PATH` extended by `?` + the canonical query (params minus `rest_route`, sorted by key, RFC 3986 encoded). Companion 1.40.0+ requires it for any request with query params, because `get_route()` doesn't include the query string and V1 alone can't protect it.

POST bodies use Laravel's `withBody($jsonBody, 'application/json')` to send the byte-exact JSON we signed. Re-encoding via `->post($url, $array)` would risk drift (key order, unicode escaping).

### Transport rules

- **TLS is verified** by default (`CLOCKWORK_COMPANION_VERIFY_TLS=true`), with a per-site exemption for broken chains; SSO and HTTP secret rotation are refused for an exempt site. `clockwork:companion-tls-check` lists the sites that would fail. Details on [Security model](/docs/architecture/security-model).
- **Mutating requests are sent exactly once** — no resend when a 2xx comes back as non-JSON, no retry after a timeout or HTTP error. Reads may retry, and each retry is re-signed with a fresh timestamp.
- **Secret rotation is two-phase**: the site holds the new secret as pending, Control confirms the site answers with it, then stores it.
- Multisite sites get a longer default timeout (`CLOCKWORK_COMPANION_TIMEOUT_MULTISITE`, 60s vs 30s).

### Response decoding & prefix salvaging

All structured responses from Companion are decoded via `ClockworkCompanionClient::getJson()` and `postJson()`. When a site injects noise before its response (such as PHP notices, plugin output, or timezone-redirect stubs), the client attempts to salvage the payload by scanning for the first `{` or `[` character. If parsing fails entirely, it throws a clear `RuntimeException` with an excerpt of the raw body.

During installation, `CompanionInstaller` pushes the secret via `wp db query` (SQL on stdin) and executes `wp cache flush` as a decoupled, best-effort command so transient cache-flush failures never block an otherwise successful install.

## Capabilities — per-site feature gates

`Plugin::CAPABILITIES` advertises what the plugin version supports, via `/health`. The current list on the Companion release branch (Control's bundled default is `CLOCKWORK_COMPANION_VERSION`, `1.44.1` in `config/clockwork.php`):

```
contact-form-test, lockouts, wordfence-blocks, plugins, admins, wp-cron,
comments-summary, snapshot, backups-report, admin-ui, sso, updates,
action-log, security-scans, malware-scan, secret-rotate, auth-audit,
traffic-report, resource-sampler, resource-sampler-toggle,
form-subscriptions, lockouts-unlock, gatekeeper, post-update-verify,
two-factor, white-label, comments-moderation, maintenance-mode,
code-snippets, cache-flush, backup-create, connection-key, backup-restore,
database-optimize, plugin-lifecycle, debug-log, environment,
update-exceptions, client-notifications
```

`gatekeeper` was missing from releases 1.40 through 1.43.2 (Gatekeeper was lost from those builds) and returned in 1.44.0. While it's missing on an older install, the nightly Gatekeeper push skips the site and names it, and `clockwork:detect-login-protection-loss` alerts if the site has no login limiter at all — see [Features → Gatekeeper](/docs/features/gatekeeper).

Refreshed per-site daily (06:25) by `clockwork:refresh-companion-capabilities` into `sites.companion_capabilities`. Clockwork Control-side commands cap-gate their work — a feature requiring `'sso'` skips sites where it isn't advertised, instead of getting a 404 from a too-old plugin. Site Maintenance still gates only on `companion_installed`, not the `maintenance-mode` capability.

## Routes

Read-only GETs (HMAC-signed):

- `/health` — liveness + capability detection (`/detect` is contact-form detection)
- `/snapshot` — composes `/plugins` + `/admins` + `/wp-cron` + `/comments-summary` in-process; cached 15 min into `sites.companion_snapshot` JSON column
- `/plugins`, `/admins`, `/wp-cron`, `/comments-summary` — granular reads
- `/lockouts`, `/wordfence-blocks` — what the SSH+SQL fallback used to read
- `/comments` — paginated, filterable comment listing for the Comment Moderation module (`ClockworkCompanionClient::comments()`)
- `/maintenance-mode` — current maintenance-mode status and config for the Site Maintenance module (`maintenanceMode()`)

Mutating Requests (HMAC-signed POST / DELETE):

- `DELETE /lockouts` — flush native Gatekeeper (`{prefix}clockwork_lockouts`) and legacy Limit Login Attempts Reloaded (LLAR) lockouts for an IP or username directly from the designated Agency Primary Hub console (`lockouts-unlock` capability)
- `/gatekeeper-settings` — Clockwork Control pushes Gatekeeper lockout throttling rules, progressive backoff thresholds, and white-labeled lockout screen copy. Stored in `wp_options['clockwork_gatekeeper_settings']` (`gatekeeper` capability).
- `/test-contact-form` — fire a marker-injected submission for the form-test add-on
- `/backups-report` — Clockwork Control pushes SpinupWP config + DO Spaces history, plus an `offsite_archive` field: presigned S3 download links for the site's own off-host archives, resolved by `Modules\BackupRelay\Services\BackupArchiveEnumerator` and gated on `supportsPresignedUrls()` so a disk driver that can't mint a real presigned URL never hands the client a dead-end link to Control's login screen. (Control's *own* archive listings no longer include presigned links — admins download through an audited route.)
- `/update-exceptions` — Clockwork Control pushes the active list of auto-paused plugin/theme update exceptions when failures cross the streak threshold, on operator resume, after Companion/Renegade install or upgrade, and during the daily 06:45 catch-up. Stored in `wp_options['clockwork_update_exceptions']`. Companion renders the "Update coverage" submenu page and a dismissible warning notice on `plugins.php` / `themes.php` (`update-exceptions` capability). Older plugin versions that do not advertise the capability are a no-op.
- `/action-log/append` — Clockwork Control mirrors every meaningful action so wp-admin can show it
- `/sso/magic-link` — mint a one-time URL the operator clicks to land in wp-admin as the named admin. Control doesn't follow the returned URL as-is: it validates and rebuilds it on the site's own host (backslashes, `user@` userinfo and unknown hosts are refused), and refuses SSO entirely while the site's TLS verification is off.
- `/cache/flush` — object/page cache flush (`cache-flush` capability). Companion 1.35.0+. Clockwork Control also applies Pressable and Cloudflare layers from Control.
- `/plugins/update` — single-slug WP plugin upgrade via `Plugin_Upgrader`
- `/secret/rotate` — rotate the per-site HMAC secret (two-phase; refused over HTTP while the site's TLS verification is off — rotate over SSH instead)
- `/malware-scan` — run the in-WP malware probe (PHP-in-uploads, obfuscated-eval signatures, recently-touched wp-config). Returns findings as `{findings: [{kind, path, evidence}], scanned_at, scanned_files_count}`. Called nightly by `clockwork:run-companion-malware-scans`. Bypasses Cloudflare entirely — replaces SiteCheck's role on CF-fronted sites where Sucuri's external scanner gets 403'd at the edge. SSH wp-cli fallback exists for sites without the Companion installed.
- `/post-update-verify` — post-update state verification and repair (v1.21.3+). Clockwork Control POSTs the expected active-plugin list and active theme after every successful update. Companion compares against current WordPress state, re-activates any plugin that went inactive, restores the theme if it changed, and returns a `{ok, repairs: [{type, slug, detail}]}` payload. Gated on the `post-update-verify` capability; sites with older Companion versions skip this call silently.
- `/security-summary-report` — Pressable-only vulnerability alerts + Defensive Mode status (v1.31.6+). Clockwork Control pushes known plugin/theme CVEs (Pressable's own feed) and edge-cache Defensive Mode's on/off state; Companion stores it in `wp_options['clockwork_companion_pressable_security_summary']` and renders it on the Security admin page. Defensive Mode is status-only by design — no client-facing toggle. Called daily by `clockwork:pressable-security-summary-report`.
- `/comments/moderate` — bulk approve/hold/spam/trash/delete on one or more comment IDs (`moderateComments()`), driving the Comment Moderation dashboard tab
- `/comments/cleanup` — purge spam and trash comments older than N days (`cleanupComments()`); called weekly by `clockwork:cleanup-spam-comments`
- `/maintenance-mode` — enable/disable maintenance mode with an optional custom title, message, and bypass secret key (`setMaintenanceMode()`)
- `/code-snippet` — execute a snippet of PHP in a sandboxed, output-buffered context and return its output, return value, and timing (`executeCodeSnippet()`); powers the Code Snippets workbench
- `/backup/create` — create full off-site backup streaming directly to AWS S3 Glacier Instant Retrieval. Receives presigned S3 PUT URL + headers. Companion validates the URL is public HTTPS (no private/reserved IPs, no redirects) **before** dumping, then dumps DB via `$wpdb` to gzipped SQL, compresses `wp-content/`, streams to S3 via curl (TLS host verified, CR/LF headers refused), cleans up temporary files, and returns `{ok, size_bytes, sha256, duration_ms}`. Powers standalone and direct off-site site backups.
- `/backup/restore/stage` — download a presigned archive GET, verify SHA-256, unpack. Same public-HTTPS URL rule as create; zip-slip entries abort.
- `/backup/restore/status` — GET poll of staged restore (does not consume the HMAC replay guard).
- `/backup/restore/apply` — maintenance on, prefix-scoped SQL import, file copy-over, caches flushed. Confirm domain + matching `archive_key`; fail-closed if anything breaks after maintenance is on.

## Snapshot cache

The `sites.companion_snapshot` JSON column holds the last `/snapshot` payload. Refreshed nightly at **01:30 ET** by `clockwork:refresh-companion-snapshot` (run in the background so it doesn't hold up the rest of the schedule; the nightly plugin-update run starts when it finishes), again at **03:50 UTC** (no timezone set on that entry, so it runs on the app timezone) with `--pending-updates-only` for sites where SpinupWP reports updates but the cached snapshot shows none, and on-demand per-site after any update batch from the Updates page (via `RefreshSnapshotsAfterBatch`). UI reads from the cached column, never live — so an offline site shows yesterday's data with a timestamp instead of a spinner.

The Issues "WordPress plugins out of date" section reads `companion_snapshot.plugins.counts.updates_available > 0` via `JSON_EXTRACT()`.

## Push pattern (Round 1.5+)

Several Companion routes accept Clockwork Control-pushed data so the plugin can render it in wp-admin without making outbound calls of its own. The `/backups-report` and `/action-log/append` routes are the workhorses. The pattern:

- Clockwork Control is the source of truth (it computed the data).
- Companion stores the latest payload in `wp_options` (autoload off).
- The plugin's admin pages read the option and render. No outbound calls.

Result: Companion can show backup history, scan history, performance scans, and uptime data without ever needing to call Clockwork Control.

## SSO

`POST /sso/magic-link` mints a 192-bit nonce, stores it in `wp_options[clockwork_sso_<nonce>]` with a 60-second TTL, and returns a `?clockwork_sso=<nonce>` URL. Clockwork Control redirects the operator's tab to it. Companion's `Sso\Interceptor` runs on `init` priority 1, validates and **deletes** the option (one-time semantics), then `wp_set_auth_cookie($userId, false)` + `wp_safe_redirect`.

Skips the site's own 2FA prompt — same as `wp-cli user create-session`. Every SSO login is recorded in Control's action log (`sso_login`), and SSO is refused when the response can't be authenticated (TLS exemption).

The update flow's wp-admin fallback (used when a site can't update over REST) logs in **only as an agency account** — an administrator whose email is on the Agency Primary Hub domain — never as an arbitrary client admin.

## White Labeling & Feature Gating

- **White Labeling hub (v1.33.0+, consolidated in v1.4.0, upgraded in v1.6.5, locked down in v1.7.3)**: Configured under `/settings/companion` (the Agency Branding pillar). Features a Master Agency Brand Palette cascading primary and accent colors across Companion (wp-admin), Client Reports, and Notification Emails. Includes dedicated `<x-color-picker>` Blade components, two-tone header contrast (`CompanionBrandingManager::deriveMediumTone` and `deriveSoftColor`), separated `brand_text` (admin header bar) vs `menu_title` (sidebar menu), and strict logo validation (`png, jpg, jpeg, webp` — rejecting SVG) with automatic disk cleanup. `/settings/wordpress-plugins` is a **separate, unrelated page** under Fleet Policies. See [Features → Companion Branding](/docs/features/companion-branding).
- **Public Admin Menu Visibility**: The parent Companion and Renegade menus are publicly visible to all site administrators (`manage_options`). Client site admins can see their Activity, Uptime, Security, 2FA, Performance, Forms, and Backups. Advanced infrastructure settings (Gatekeeper, Connection secrets, update pauses, cache flushing) are gated on `Menu::currentUserIsAgency()`.
- **Dynamic Hub Detection (`WhiteLabel::getUnlockHubDomain()`)**: Emergency remote lockout recovery (`Clockwork → Unlock`) only appears on the site matching the configured Agency Primary Hub domain (`unlock_hub_domain` in `/settings/companion`; the shipped default is the maintainer agency's own domain, so set yours), or when overridden by the `CLOCKWORK_UNLOCK_HUB` constant in `wp-config.php`. Subdomain hubs (e.g. `support.customagency.com`) allow authorized staff email addresses from both the parent domain (`*@customagency.com`) and subdomain. Client sites never show this tool; unauthorized attempts return HTTP 403 `wp_die` and AJAX requests return 403 JSON errors.
- **Permanent White-Label Lockdown**: Local in-WP branding editing (`admin.php?page=clockwork-branding`) is permanently removed and returns HTTP 403 Forbidden. All branding is managed centrally in Clockwork Control and pushed over HMAC REST.
- **Traffic Tab Visibility**: Managed via `Site::canViewCompanionTraffic()`, conditionally hiding the Traffic tab in client wp-admin when SSH access or traffic rollups are unavailable on the host.

## Where to find each piece

- Plugin: the `clockwork-companion` repo (local checkout at `CLOCKWORK_COMPANION_LOCAL_PATH`)
- Plugin entry: `clockwork-companion.php` + `src/Plugin.php`
- Installers: `app/Services/Companion/CompanionInstaller.php` (SSH) + `modules/Pressable/src/PressableCompanionInstaller.php` (Pressable async commands)
- Shared tarball acquisition: `app/Services/Companion/CompanionTarballBuilder.php`
- HTTP client: `app/Services/Companion/ClockworkCompanionClient.php`
- Config: `config/clockwork.php` → `companion` key (+ `pressable` key for the transport)
- Site columns: `companion_installed`, `companion_version`, `companion_capabilities`, `companion_secret` (encrypted), `companion_last_seen_at`, `companion_snapshot` (JSON)
- UI: `resources/views/dashboard/site/tab-settings.blade.php`, `resources/views/dashboard/issues.blade.php`
