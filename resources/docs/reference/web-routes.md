---
title: Web routes
section: Reference
order: 20
updated: 2026-11-25
author: Aaron Reimann
tags: [reference, routes, http, security]
tracks: [routes/web.php, routes/install.php, modules/*/routes/web.php, app/Http/Middleware/EnsureUserIsAdmin.php, app/Http/Controllers/SiteScreenshotController.php]
---

Every registered HTTP route, grouped by area. Generated from `php artisan route:list --json` on 2026-11-12 (375 routes); purposes were carried over from the previous hand-written version where the route still exists, and otherwise the handler is shown. See [Architecture → Request lifecycle](/docs/architecture/request-lifecycle) for the middleware pipeline.

For a live listing:

```bash
php artisan route:list
php artisan route:list --middleware=admin   # just the admin-only ones
```

## Reading the Access column

- **public** — no sign-in. Only the sign-in/OAuth routes, the installer, the public client-report view, `/up`, Laravel's signed-URL file route and three marketing redirects.
- **operator** — `auth` + `active` (signed in, account not revoked). Both roles can use it.
- **admin** — additionally behind the `admin` middleware (`EnsureUserIsAdmin`). As its docblock puts it: admin for anything that changes fleet/server configuration or security posture, manages users, credentials, recipients or integrations, deletes records, or runs a root-level action on a server; operators keep viewing and routine site-level work. An operator gets a 403 and no longer sees the controls for these routes. `RouteRoleBoundaryTest` walks this table and fails on any state-changing route that is neither `admin` nor on its explicit operator allow-list.
- **admin.input** — `admin.input:action,delete` on the comment-moderation bulk route: operators can moderate, but a request whose `action` is `delete` (permanent deletion) needs an admin.
- `N/min` — a `throttle:N,1` rate limit.

**Module routes.** Many routes live in a module's own `routes/web.php` (`modules/*/routes/web.php`) and are only registered while that module is enabled (`ModuleStateResolver`, read from `installed_modules`). This listing was taken with no database, where every module counts as enabled, so it's the full superset — e.g. `/client-reports/*`, `/clients/*`, `/ai-remedy/*`, `/email-auth/*`, `/feedback/*`, `/snippets/*`, `/forms`, `/settings/exploit-shield/*`, `/settings/bill-com/*`, `/settings/slack`, `/settings/mattermost`, `/auth/github/*`, `/auth/microsoft/*` and the per-site comments/maintenance routes disappear when their module is off.

**Installer.** `/install/*` is gated by `EnforceInstallerGate`: once installed it 404s (except the one-time `/install/done`), and reopening it needs the token printed by `clockwork:installer:reopen`.

**Public client reports.** `/reports/view/{token}` is reachable without sign-in by anyone holding the report's unguessable token, rate-limited to 60/min. On an instance behind a public Cloudflare Tunnel hostname that means "anyone with the link".

## Public (no sign-in)

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/auth/github/callback` | public, 10/min | `GitHubAuthController@callback` |
| GET | `/auth/github/redirect` | public, 10/min | `GitHubAuthController@redirect` |
| GET | `/auth/google/callback` | public, 10/min | Where Google sends the user back. Allowlist check happens here. |
| GET | `/auth/google/redirect` | public, 10/min | Starts the Google OAuth flow. |
| GET | `/auth/microsoft/callback` | public, 10/min | `MicrosoftAuthController@callback` |
| GET | `/auth/microsoft/redirect` | public, 10/min | `MicrosoftAuthController@redirect` |
| GET | `/dev-login` | public | Passwordless login of the first active user. **404 unless `CLOCKWORK_DEV_LOGIN_ENABLED=true` and `APP_ENV=local` and the request is un-proxied loopback.** Optional `?redirect=` must be a same-origin path. |
| GET | `/install` | public, 30/min | `InstallerController@welcome` |
| GET | `/install/admin` | public, 30/min | `InstallerController@admin` |
| POST | `/install/admin` | public, 30/min | `InstallerController@saveAdmin` |
| GET | `/install/app` | public, 30/min | `InstallerController@app` |
| POST | `/install/app` | public, 30/min | `InstallerController@saveApp` |
| GET | `/install/database` | public, 30/min | `InstallerController@database` |
| POST | `/install/database` | public, 30/min | `InstallerController@saveDatabase` |
| POST | `/install/database/test` | public, 30/min | `InstallerController@testDatabase` |
| GET | `/install/done` | public, 30/min | `InstallerController@done` |
| GET | `/install/google` | public, 30/min | `InstallerController@google` |
| POST | `/install/google` | public, 30/min | `InstallerController@saveGoogle` |
| POST | `/install/google/skip` | public, 30/min | `InstallerController@skipGoogle` |
| GET | `/install/hosting` | public, 30/min | `InstallerController@hosting` |
| POST | `/install/hosting` | public, 30/min | `InstallerController@saveHosting` |
| POST | `/install/hosting/skip` | public, 30/min | `InstallerController@skipHosting` |
| GET | `/install/mail` | public, 30/min | `InstallerController@mail` |
| POST | `/install/mail` | public, 30/min | `InstallerController@saveMail` |
| POST | `/install/mail/skip` | public, 30/min | `InstallerController@skipMail` |
| POST | `/install/mail/test` | public, 30/min | `InstallerController@testMail` |
| GET | `/install/review` | public, 30/min | `InstallerController@review` |
| POST | `/install/run` | public, 30/min | `InstallerController@install` |
| POST | `/install/unlock` | public, 30/min | `InstallerController@unlockExisting` |
| GET | `/install/vps` | public, 30/min | `InstallerController@vps` |
| POST | `/install/vps` | public, 30/min | `InstallerController@saveVps` |
| POST | `/install/vps/skip` | public, 30/min | `InstallerController@skipVps` |
| GET | `/login` | public | Sign-in page: email + password form plus a button for each configured provider (Google, GitHub, Microsoft). |
| POST | `/login` | public, 5/min | Email + password sign-in. One generic failure message for every reason, and unknown emails take the same time as wrong passwords. |
| ANY | `/privacy` | public | Redirect to the project's privacy page on clockworkcontrol.com. |
| GET | `/reports/view/{token}` | public, 60/min | Read-only client report for whoever holds the token. Loads no third-party (CDN) scripts; still renders when the site has since been archived. |
| ANY | `/sms-opt-in` | public | Redirect to the SMS opt-in page on clockworkcontrol.com. |
| GET/PUT | `/storage/{path}` | public | Laravel's built-in route for the private `local` disk (`'serve' => true`). Only answers a valid temporary signed URL; anything else is a 403/404. |
| ANY | `/terms` | public | Redirect to the terms page on clockworkcontrol.com. |
| GET | `/up` | public | Laravel health check (200 when the app boots). |

## Dashboard, search, downloads & docs

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/` | operator | Fleet dashboard (cards sorted by health). Server-centric — Pressable sites (no `server` row) don't appear here; see `/sites` below. |
| GET | `/companion/download` | operator | Stream compiled `clockwork-companion.zip` plugin package for manual WP Admin upload. |
| GET | `/docs` | operator | Docs index. |
| GET | `/docs/{path}` | operator | A single doc page. Slug regex restricts to `[a-z0-9\-/]+`. |
| GET | `/downloads` | operator | `CompanionDownloadController@index` |
| GET | `/forms` | operator | Fleet-wide contact-form-test inventory. Provided by `Modules\ContactForms` (self-registered via its `ServiceProvider::boot()`), not core `routes/web.php`. The `forms` site-detail tab only appears when the module is enabled. |
| POST | `/logout` | operator | Sign out. |
| GET | `/maintenance-history` | operator | Action-log review across the fleet. |
| GET | `/renegade/download` | operator | `CompanionDownloadController@downloadRenegadeZip` |
| GET | `/search/global` | operator | Unified global search endpoint for Command Palette (`⌘K`), querying servers and sites with live status indicators. |
| GET | `/search/sites` | operator | JSON site search (focused with `/`). |
| GET | `/styleguide` | operator | Developer design system styleguide (`StyleguideController`) — interactive workbench displaying color tokens, buttons, form controls, badges, and modal components. |

## Servers

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| POST | `/servers` | **admin** | Create. Launches background `clockwork:import-spinupwp` + poll after save so SpinupWP-side moves and existing sites attach without blocking. |
| GET | `/servers/credentials` | **admin** | `ServerCredentialsController@bulk` |
| POST | `/servers/credentials` | **admin** | `ServerCredentialsController@bulkUpdate` |
| GET | `/servers/credentials/feed` | **admin** | `ServerCredentialsController@feed` |
| POST | `/servers/credentials/feed` | **admin** | `ServerCredentialsController@feedParse` |
| POST | `/servers/credentials/feed/apply` | **admin** | `ServerCredentialsController@feedApply` |
| GET | `/servers/new` | **admin** | New-server form. |
| POST | `/servers/refresh-gridpane` | operator | `ServersController@refreshFromGridPane` |
| POST | `/servers/refresh-spinupwp` | operator | Fleet-wide on-demand background re-run of `clockwork:import-spinupwp` + `clockwork:poll-servers`. Surfaces from the dashboard "Refresh from SpinupWP" button and every server header. Same idempotent command the 03:30 cron runs. |
| POST | `/servers/refresh-turnkeywp` | operator | `ServersController@refreshFromTurnkeyWp` |
| DELETE | `/servers/{server}` | **admin** | Remove. |
| POST | `/servers/{server}/auto-ban-llar` | **admin** | `ServersController@toggleAutoBanLlar` |
| POST | `/servers/{server}/auto-ban-wordfence` | **admin** | `ServersController@toggleAutoBanWordfence` |
| POST | `/servers/{server}/ban-ip` | **admin** | Manual ban. |
| PATCH | `/servers/{server}/credentials` | **admin** | `ServerCredentialsController@update` |
| GET | `/servers/{server}/edit` | **admin** | `ServerCredentialsController@edit` |
| POST | `/servers/{server}/provision/fail2ban` | **admin** | One-time fail2ban setup. |
| POST | `/servers/{server}/reboot` | **admin** | `ServerUpdateController@reboot` |
| POST | `/servers/{server}/reboot/cancel` | **admin** | `ServerUpdateController@cancelReboot` |
| POST | `/servers/{server}/reboot/probe` | operator | `ServerUpdateController@probeReboot` |
| POST | `/servers/{server}/recheck-health` | operator | On-demand metrics re-poll for one server. |
| PATCH | `/servers/{server}/tags` | **admin** | Assign tier tags. |
| POST | `/servers/{server}/test` | **admin** | Test SSH. |
| POST | `/servers/{server}/toggle-ignore` | **admin** | Pause polling. |
| POST | `/servers/{server}/update/cancel` | **admin** | `ServerUpdateController@cancel` |
| POST | `/servers/{server}/update/queue` | **admin** | `ServerUpdateController@queue` |
| GET | `/servers/{server}/{tab?}` | operator | Server detail. `tab` ∈ `sites|stats|updates|bans|settings`. |

## Sites

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/sites` | operator | Fleet-wide Sites list across every host, paginated + filterable by provider/domain. |
| POST | `/sites` | **admin** | `SitesController@store` |
| GET | `/sites/create` | **admin** | `SitesController@create` |
| POST | `/sites/{siteId}/unarchive` | **admin** | `SitesController@unarchive` |
| POST | `/sites/{site}/archive` | **admin** | `SitesController@archive` |
| POST | `/sites/{site}/auto-updates/toggle` | operator | Per-site nightly auto-update opt-in/out. |
| PATCH | `/sites/{site}/backup-relay` | **admin** | Per-site Glacier backup toggle + cadence (`daily` / `twice_weekly` / `weekly`). Custom/standalone sites only. |
| POST | `/sites/{site}/backup-relay/restore/apply` | **admin** | `SitesController@backupRelayRestoreApply` |
| POST | `/sites/{site}/backup-relay/restore/discard` | **admin** | `SitesController@backupRelayRestoreDiscard` |
| GET | `/sites/{site}/backup-relay/restore/precheck` | **admin** | `SitesController@backupRelayRestorePrecheck` |
| POST | `/sites/{site}/backup-relay/restore/stage` | **admin** | `SitesController@backupRelayRestoreStage` |
| GET | `/sites/{site}/backup-relay/restore/status` | **admin** | `SitesController@backupRelayRestoreStatus` |
| POST | `/sites/{site}/backup-relay/run-now` | operator | Backup Now for one custom site (`clockwork:backup-relay-run --site={id} --force` in the background). |
| GET | `/sites/{site}/backups-history` | operator | JSON backup history. Returns DigitalOcean Spaces backup runs, S3 Glacier Relay archives, and a `schedule` block (enabled / frequency / last / next) for the Backups widget. |
| POST | `/sites/{site}/bans/unban-all` | **admin** | `SitesController@unbanAll` |
| POST | `/sites/{site}/bans/{blockedIp}/unban` | **admin** | `SitesController@unbanIp` |
| POST | `/sites/{site}/cache/purge` | operator | Queue a best-effort cache flush (Companion, Pressable, Cloudflare). |
| POST | `/sites/{site}/care-plan` | **admin** | `SitesController@toggleCarePlan` |
| POST | `/sites/{site}/care-plan/clear-override` | **admin** | `SitesController@clearCarePlanOverride` |
| PATCH | `/sites/{site}/cert` | operator | `SitesController@updateCert` |
| POST | `/sites/{site}/cert/recheck` | operator | `SitesController@recheckCert` |
| GET | `/sites/{site}/comments` | operator | `SiteCommentsController@index` |
| POST | `/sites/{site}/comments/cleanup` | **admin** | `SiteCommentsController@cleanup` |
| POST | `/sites/{site}/comments/moderate` | operator (deletion: admin) | `SiteCommentsController@moderate` |
| POST | `/sites/{site}/companion/plugin-update` | operator | `SitesController@updatePlugin` |
| POST | `/sites/{site}/companion/push-update` | operator | `SitesController@pushCompanionData` |
| POST | `/sites/{site}/companion/refresh-snapshot` | operator | `SitesController@refreshCompanionSnapshot` |
| POST | `/sites/{site}/companion/sso` | operator | `SitesController@ssoLaunch` |
| PATCH | `/sites/{site}/companion/tls-verify` | **admin** | Per-site **Verify TLS certificate** switch for Companion calls (`verify` boolean). Logged to the action log. While off, SSO and HTTP secret rotation are refused for the site. |
| POST | `/sites/{site}/contact-form/install-companion` | **admin** | `SitesController@installCompanion` |
| POST | `/sites/{site}/contact-form/rotate-secret` | **admin** | `SitesController@rotateCompanionSecret` |
| POST | `/sites/{site}/domain/recheck` | operator | `DomainExpirationController@recheck` |
| POST | `/sites/{site}/email-vuln-report` | operator | Email a plugin-vulnerability summary for one site. |
| POST | `/sites/{site}/fetch-db-creds` | **admin** | Fetch WP DB credentials over SSH for a single site. |
| POST | `/sites/{site}/form-tests` | operator | `FormsController@store` |
| PATCH | `/sites/{site}/form-tests/{cft}` | operator | `FormsController@update` |
| DELETE | `/sites/{site}/form-tests/{cft}` | operator | `FormsController@destroy` |
| POST | `/sites/{site}/form-tests/{cft}/test-now` | operator | `FormsController@testNow` |
| PATCH | `/sites/{site}/gatekeeper` | **admin** | `SitesController@updateGatekeeperSettings` |
| POST | `/sites/{site}/gatekeeper/push` | **admin** | Push effective Gatekeeper lockout settings to this site immediately via HMAC REST. |
| POST | `/sites/{site}/inactive` | **admin** | Fleet-wide inactive toggle — site stays visible everywhere, excluded from Issues/nav badge/routine-maintenance alerts. See [Features → Inactive sites](/docs/features/inactive-sites). |
| POST | `/sites/{site}/install-companion` | **admin** | Install Companion via the host's installer (`$site->host()->companionInstaller()`). One install per site at a time. |
| GET | `/sites/{site}/install-companion/status` | operator | `SitesController@installCompanionStatus` |
| PATCH | `/sites/{site}/layout` | operator | `SitesController@updateLayout` |
| GET | `/sites/{site}/maintenance-mode` | operator | `SiteMaintenanceController@show` |
| POST | `/sites/{site}/maintenance-mode` | **admin** | `SiteMaintenanceController@update` |
| PATCH | `/sites/{site}/notes` | operator | `SitesController@updateNotes` |
| POST | `/sites/{site}/notifications/subscribers` | **admin** | Sync alert subscriber recipients for this site. |
| POST | `/sites/{site}/notifications/subscribers/create` | **admin** | Create and attach a new client alert recipient for this site. |
| POST | `/sites/{site}/pressable/flush-object-cache` | operator | `SitesController@flushPressableObjectCache` |
| GET | `/sites/{site}/pressable/resource-metrics` | operator | `SitesController@pressableResourceMetrics` |
| POST | `/sites/{site}/refresh-wp-plugins` | operator | Re-probe via SSH. |
| GET | `/sites/{site}/screenshot` | operator | The site's cached homepage screenshot, served from the private disk with `Cache-Control: private`. Replaces the old public `/storage/screenshots/{id}.jpg` URLs. |
| POST | `/sites/{site}/seo/pre-flight-check` | operator | `SeoPreflightController@preflight` |
| PATCH | `/sites/{site}/settings-layout` | operator | Save the per-site Settings tab card order (`layout[]` of card keys) to `sites.settings_layout`; `reset=1` clears it back to the default order. JSON for XHR, redirect otherwise. |
| POST | `/sites/{site}/uptime-body-check` | operator | Per-site skip of the white-screen body-length check (parked / SPA / gated homepages). |
| POST | `/sites/{site}/uptime-ignore` | **admin** | `SitesController@toggleUptimeIgnore` |
| PATCH | `/sites/{site}/uptime-keyword` | operator | Optional homepage keyword the 5-minute probe must find. |
| POST | `/sites/{site}/uptime-monitoring` | **admin** | `SitesController@toggleUptimeMonitoring` |
| POST | `/sites/{site}/uptime/recheck` | operator | On-demand uptime probe for one site. |
| POST | `/sites/{site}/work-logs` | operator | `SiteWorkLogsController@store` |
| PATCH | `/sites/{site}/work-logs/{workLog}` | operator | `SiteWorkLogsController@update` |
| DELETE | `/sites/{site}/work-logs/{workLog}` | operator | `SiteWorkLogsController@destroy` |
| GET | `/sites/{site}/{tab?}` | operator | Site detail. `tab` ∈ `overview|traffic|bans|security|performance|settings|forms|updates`. For a Pressable site, `traffic`/`bans` fall back to `overview` (no SSH/server access to source either from). |

## Updates

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/updates` | operator | Fleet-wide plugin/theme/core/translation updates page. |
| GET | `/updates/batches/{batchId}/status` | operator | Batch progress JSON (UUID-constrained), polled every 3s by the live progress widget on `/updates`. |
| POST | `/updates/bulk-ignore` | operator | `UpdatesController@bulkIgnore` |
| POST | `/updates/bulk-unignore` | operator | `UpdatesController@bulkUnignore` |
| POST | `/updates/bulk-update` | operator | Queue a batch of `plugin_update_jobs` for the selected targets. |
| GET | `/updates/care-plan` | operator | Curation page — per-site auto-update opt-in/out toggles. |
| POST | `/updates/settings` | **admin** | `UpdatesController@updateSettings` |

## Issues, monitoring & capacity

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/capacity` | operator | Shared-server capacity / over-quota table. |
| GET | `/capacity/settings` | operator | `CapacityController@settings` |
| PATCH | `/capacity/settings` | **admin** | `CapacityController@updateSettings` |
| POST | `/capacity/site-metrics/toggle` | **admin** | Pause/resume fleet-wide Companion resource-sampler collection, then push the new flag in the background. See [Features → Dashboard](/docs/features/dashboard) ("Per-site CPU collection toggle"). |
| GET | `/issues` | operator | Consolidated "what needs human eyes." |
| POST | `/issues/category-level` | **admin** | `IssuesController@updateCategoryLevel` |
| POST | `/issues/category-levels` | **admin** | `IssuesController@updateAllCategoryLevels` |
| POST | `/issues/category-levels/reset` | **admin** | `IssuesController@resetCategoryLevels` |
| POST | `/issues/fetch-all-db-creds` | **admin** | Bulk-fetch missing WP DB credentials over SSH for all eligible sites (background `clockwork:extract-wp-configs`). |
| POST | `/issues/ignore` | **admin** | `IssuesController@ignore` |
| DELETE | `/issues/orphans/{siteId}` | **admin** | Remove an orphaned site row (archives it via `archived_at`). Confirm dialog required. |
| POST | `/issues/poll-servers` | operator | Re-poll all servers on demand from the Issues page (background `clockwork:poll-servers`). |
| POST | `/issues/unignore/{ignoredIssue}` | **admin** | `IssuesController@unignore` |
| GET | `/monitoring` | operator | Fleet uptime status board. |
| POST | `/monitoring/events/{event}/classify` | operator | `MonitoringController@classifyEvent` |
| POST | `/monitoring/refresh` | operator | On-demand fleet uptime re-check (background `clockwork:check-site-uptime`). |
| GET | `/monitoring/settings` | operator | `MonitoringController@settings` |
| PATCH | `/monitoring/settings` | **admin** | `MonitoringController@updateSettings` |
| POST | `/monitoring/sites/{site}/classify-outage` | operator | `MonitoringController@classifyOutage` |

## Security, bans & review queue

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/bans` | operator | `BansController@index` |
| GET | `/bans/active` | operator | `BansController@active` |
| GET | `/bans/history` | operator | `BansController@history` |
| POST | `/bans/prune` | **admin** | `BansController@bulkClear` |
| GET | `/bans/queue` | operator | `BansController@queue` |
| PATCH | `/bans/retention` | **admin** | `BansController@updateRetention` |
| GET | `/blocked-ips` | operator | closure |
| POST | `/blocked-ips/{blockedIp}/unban` | **admin** | Global unban. |
| GET | `/email-auth` | operator | Email authentication fleet overview table: SPF lookup counts, DMARC policies, DKIM status, and detailed slide-over inspector (subtab under `/security/email-auth`). |
| GET | `/email-auth/domains/{domain:domain}/notify` | operator | `EmailAuthClientNoticeController@create` |
| POST | `/email-auth/domains/{domain:domain}/notify` | operator | `EmailAuthClientNoticeController@store` |
| POST | `/email-auth/domains/{domain:domain}/notify/preview` | operator | `EmailAuthClientNoticeController@preview` |
| DELETE | `/email-auth/domains/{domain}` | **admin** | Soft-delete a domain from tracking, removing it from views and scheduled weekly checks. |
| POST | `/email-auth/domains/{domain}/ignore` | **admin** | Toggle advisory ignore state for a domain (silences degradation alerts for externally-managed client DNS). |
| POST | `/email-auth/domains/{domain}/selectors` | operator | Update custom DKIM selector probing list for a specific client domain. |
| POST | `/email-auth/scan` | operator | Trigger on-demand DNS verification scan for a single domain. |
| POST | `/email-auth/scan-all` | operator | Trigger on-demand fleet-wide background DNS verification scan across all active domains. |
| GET | `/review` | operator | closure |
| POST | `/review/auto-approve/toggle` | **admin** | Toggle auto-approve-repeats. |
| POST | `/review/bulk-approve` | **admin** | `ReviewQueueController@bulkApprove` |
| POST | `/review/bulk-dismiss` | **admin** | `ReviewQueueController@bulkDismiss` |
| POST | `/review/{entry}/approve` | operator | `ReviewQueueController@approve` |
| POST | `/review/{entry}/dismiss` | operator | `ReviewQueueController@dismiss` |
| GET | `/security/admins` | operator | Fleet WordPress administrator directory and allowlist. |
| PATCH | `/security/admins/allowlist` | **admin** | Save approved admin email domains/emails. |
| POST | `/security/admins/{site}/ignore` | **admin** | `SecurityAdminsController@ignore` |
| DELETE | `/security/admins/{site}/ignore/{ignoredWpAdmin}` | **admin** | `SecurityAdminsController@unignore` |
| GET | `/security/scans` | operator | Per-site security scan inventory. |
| POST | `/security/scans/{site}/allowlist` | **admin** | Add a `(path, bucket)` to the core-checksum allowlist. |
| DELETE | `/security/scans/{site}/allowlist/{entry}` | **admin** | Remove an allowlist entry. |
| GET | `/security/scans/{site}/file` | operator | View a flagged core-checksum file's contents (SSH read, path-validated against the latest scan). |
| POST | `/security/scans/{site}/run` | operator | Manual scan trigger. |

## Operations (fleet OS updates)

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/operations` | operator | closure |
| GET | `/operations/server-updates` | operator | Fleet-wide apt-update dashboard. Lists every non-ignored server with its latest `server_update_snapshots` row. Legacy `/operations/system-updates` 301-redirects here. |
| POST | `/operations/server-updates/queue-bulk` | **admin** | Bulk-queue apt-update jobs for selected servers. Reuses single-server transition guards (skip ignored / inflight / no-SSH). |
| POST | `/operations/server-updates/refresh` | operator | On-demand fleet poll. Runs detached background poll. |
| GET | `/operations/server-updates/refresh` | operator | `OperationsUpdatesController@refreshRedirect` |
| GET | `/operations/system-updates` | operator | closure |
| POST | `/operations/system-updates/queue-bulk` | **admin** | `OperationsUpdatesController@queueBulk` |
| POST | `/operations/system-updates/refresh` | operator | `OperationsUpdatesController@refresh` |
| GET | `/operations/system-updates/refresh` | operator | `OperationsUpdatesController@refreshRedirect` |

## Clients & client reports

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/client-reports` | operator | `ClientsOverviewController@index` |
| GET | `/client-reports/clients/{client}` | operator | `ClientsOverviewController@show` |
| POST | `/client-reports/generate` | operator | `ClientReportsController@generate` |
| GET | `/client-reports/reports` | operator | `ClientReportsController@index` |
| POST | `/client-reports/reports/recompile` | operator | `ClientReportsController@recompileMany` |
| POST | `/client-reports/reports/send` | operator | `ClientReportsController@sendMany` |
| GET | `/client-reports/schedules` | operator | `SchedulesController@index` |
| POST | `/client-reports/schedules` | **admin** | `SchedulesController@store` |
| POST | `/client-reports/schedules/approval` | **admin** | `SchedulesController@setApproval` |
| GET | `/client-reports/schedules/create` | **admin** | `SchedulesController@create` |
| POST | `/client-reports/schedules/quick-all` | operator | `SchedulesController@quickStoreAll` |
| POST | `/client-reports/schedules/quick/{site}` | operator | `SchedulesController@quickStore` |
| PUT/PATCH | `/client-reports/schedules/{schedule}` | **admin** | `SchedulesController@update` |
| DELETE | `/client-reports/schedules/{schedule}` | **admin** | `SchedulesController@destroy` |
| GET | `/client-reports/schedules/{schedule}/edit` | **admin** | `SchedulesController@edit` |
| POST | `/client-reports/schedules/{schedule}/send-now` | operator | `SchedulesController@sendNow` |
| PATCH | `/client-reports/schedules/{schedule}/toggle` | operator | `SchedulesController@toggle` |
| GET | `/client-reports/templates` | operator | `TemplatesController@index` |
| POST | `/client-reports/templates` | operator | `TemplatesController@store` |
| GET | `/client-reports/templates/create` | operator | `TemplatesController@create` |
| PUT/PATCH | `/client-reports/templates/{template}` | operator | `TemplatesController@update` |
| DELETE | `/client-reports/templates/{template}` | **admin** | `TemplatesController@destroy` |
| GET | `/client-reports/templates/{template}/edit` | operator | `TemplatesController@edit` |
| GET | `/client-reports/{report}` | operator | `ClientReportsController@show` |
| GET | `/client-reports/{report}/email` | operator | `ClientReportsController@email` |
| POST | `/client-reports/{report}/malware-reviewed` | operator | `ReportReviewController@markMalwareReviewed` |
| POST | `/client-reports/{report}/recompile` | operator | `ClientReportsController@recompile` |
| POST | `/client-reports/{report}/send` | operator | `ClientReportsController@send` |
| POST | `/client-reports/{report}/send-test` | operator | `ClientReportsController@sendTest` |
| GET | `/clients` | operator | `ClientsController@index` |
| POST | `/clients` | operator | `ClientsController@store` |
| GET | `/clients/{client}` | operator | `ClientsController@show` |
| PUT/PATCH | `/clients/{client}` | operator | `ClientsController@update` |
| DELETE | `/clients/{client}` | **admin** | `ClientsController@destroy` |
| POST | `/clients/{client}/assign-site` | operator | `ClientsController@assignSite` |
| POST | `/clients/{client}/unassign-site/{site}` | operator | `ClientsController@unassignSite` |

## AiRemedy

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/ai-remedy` | operator | AiRemedy audit log, incident history, filtering by status, and aggregate token cost metrics. |
| GET | `/ai-remedy/accuracy` | operator | AiRemedy diagnosis accuracy report, operator verdict statistics, automated 60-minute outcome distributions, and readiness scorecard. |
| DELETE | `/ai-remedy/runs` | **admin** | Bulk-deletes the given run `ids[]` from the incident log (executing runs are kept); logs `ai_remedy_runs_deleted`. |
| POST | `/ai-remedy/runs/hide` | **admin** | Hides the given run `ids[]` from the incident log (sets `hidden_at`). |
| POST | `/ai-remedy/runs/unhide` | **admin** | Restores hidden runs to the incident log. |
| GET | `/ai-remedy/runs/{run}` | operator | Dedicated incident forensics page: telemetry snapshot, top processes, root cause, and stdout/stderr log. |
| POST | `/ai-remedy/runs/{run}/execute` | **admin**, 10/min | Runs the operator-selected subset of a run's proposed commands (`selected: [{index, command}]`) via SSH with exit code validation; records per-command decisions; 409 for Shadow/simulation, already-run, stale (>2h) runs, or a server with a fix already running |
| POST | `/ai-remedy/runs/{run}/verdict` | operator | Authenticated operators submit diagnosis verdict (`correct`, `partial`, `wrong`, `unsure`) and optional feedback notes. |
| POST | `/ai-remedy/servers/{server}/diagnose` | **admin**, 15/min | Triggers live read-only SSH telemetry probe and OpenRouter root-cause triage |
| GET | `/ai-remedy/settings` | **admin** | AiRemedy configuration hub (model selection, automated spike watchdog toggle, CPU threshold %, and cooldown minutes). |
| POST | `/ai-remedy/settings` | **admin** | `AiRemedySettingsController@update` |
| POST | `/ai-remedy/simulate` | **admin**, 10/min | Executes safe read-only test simulation in Watch Mode |
| POST | `/ai-remedy/test-connection` | **admin**, 10/min | Validates OpenRouter API key, balance, and latency |

## Feedback & code snippets

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/feedback` | operator | Working list of all visual feedback items and discussion threads. |
| POST | `/feedback` | operator | `FeedbackController@store` |
| GET | `/feedback/pins` | operator | `FeedbackController@pins` |
| GET | `/feedback/prompt/batch` | operator | `FeedbackController@batchPrompt` |
| GET | `/feedback/prompt/download` | operator | `FeedbackController@downloadPrompt` |
| POST | `/feedback/prompt/mark-in-progress` | **admin** | `FeedbackController@markApprovedInProgress` |
| POST | `/feedback/prompt/mark-resolved` | **admin** | `FeedbackController@markApprovedResolved` |
| PATCH | `/feedback/{feedback}` | operator | `FeedbackController@update` |
| DELETE | `/feedback/{feedback}` | operator | `FeedbackController@destroy` |
| POST | `/feedback/{feedback}/approve` | **admin** | `FeedbackController@approve` |
| POST | `/feedback/{feedback}/comments` | operator | `FeedbackController@storeComment` |
| GET | `/feedback/{feedback}/prompt` | operator | `FeedbackController@claudePrompt` |
| GET | `/snippets` | operator | `CodeSnippetsController@index` |
| POST | `/snippets` | **admin** | `CodeSnippetsController@store` |
| POST | `/snippets/execute` | **admin** | `CodeSnippetsController@execute` |
| PUT | `/snippets/{snippet}` | **admin** | `CodeSnippetsController@update` |
| DELETE | `/snippets/{snippet}` | **admin** | `CodeSnippetsController@destroy` |

## Claude access

| Method | Path | Purpose |
|---|---|---|
| GET | `/settings/claude-access` | The switch, one-time setup, connector details and who is connected (`modules/Mcp`). Everyone sees their own connection. |
| PATCH | `/settings/claude-access` | Turn the network endpoint on or off. Admin only. |
| POST | `/settings/claude-access/setup` | Create the signing keys and the Claude OAuth client. Admin only. |
| POST | `/settings/claude-access/rotate-secret` | Issue a new client secret. Admin only. |
| DELETE | `/settings/claude-access/authorizations/{user}/{client}` | Disconnect one person's Claude (your own, or anyone's as admin). |
| DELETE | `/settings/claude-access/authorizations` | Disconnect everyone. Admin only. |

These exist only while the switch is on:

| Method | Path | Purpose |
|---|---|---|
| POST | `/mcp` | The MCP endpoint Claude calls. Bearer token with scope `mcp:use`, active user, 60 calls a minute per person. Not in the `web` group. |
| GET | `/.well-known/oauth-protected-resource[/mcp]`, `/.well-known/oauth-authorization-server` | Discovery documents that tell Claude where to sign in. |
| GET | `/oauth/authorize` | The consent page, after the normal Control login. Shown every time. |
| POST, DELETE | `/oauth/authorize` | Allow or refuse. |
| POST | `/oauth/token` | Exchange the sign-in code, or a refresh token, for an access token. |

## SEO

| Method | Path | Purpose |
|---|---|---|
| GET | `/seo` | Fleet SEO overview: indexability state for every active, monitored site, blocking production sites first, with links to each site's search numbers or profile (`modules/Seo`). |
| GET | `/seo/clients` | SEO clients: every site with an SEO profile, with status, last complete month's Google clicks and last sync, plus a getting-started checklist until setup is done. |
| GET | `/seo/clients/new` | Admin. Add-client form. |
| POST | `/seo/clients` | Admin. Add a client from a domain: reuses or creates the site, creates its SEO profile, queues the first sync (throttled 20/min). |
| GET | `/seo/sites/{site}` | One site's search numbers for a month (`?month=YYYY-MM`) against the previous month and last year, from stored rows only. |
| GET | `/seo/sites/{site}/profile` | SEO profile: Search Console and GA4 properties, brand terms, key events, report notes, AI impressions form. |
| PUT | `/seo/sites/{site}/profile` | Admin. Save the profile. A property or brand-terms change needs `confirm_purge`. |
| POST | `/seo/sites/{site}/properties/refresh` | Queue a refresh of the Search Console property list (throttled 6/min). |
| POST | `/seo/sites/{site}/sync` | Queue a sync for this site (throttled 6/min). |
| POST | `/seo/sites/{site}/ai-impressions` | Record a month's AI impressions from the Generative AI report, or "not available". |
| GET | `/seo/sites/{site}/rankings` | Rankings: the site's tracked keywords with latest Google position, change from the check before, ranking page, competitor positions and AI Overview, from stored checks only. Forms to add keywords and name competitors. |
| POST | `/seo/sites/{site}/rankings` | Track keywords (one per line) for the chosen devices and optional city (throttled 20/min). Needs an SEO profile. |
| PATCH | `/seo/sites/{site}/rankings/{keyword}` | Pause or resume a tracked keyword. History is kept. |
| DELETE | `/seo/sites/{site}/rankings/{keyword}` | Admin. Delete a tracked keyword and its rank history. |
| PUT | `/seo/sites/{site}/competitors` | Save up to 10 competitor domains whose positions are stored with each check. |
| GET | `/seo/sites/{site}/keyword-map` | Keyword map: the current map (or `?version=` for an older, read-only one) with checks to fix and the recommended next page. Forms to import a CSV, start a new version and fill figures. |
| POST | `/seo/sites/{site}/keyword-map/import` | Import a CSV (uploaded file or pasted text) as the new current map (throttled 10/min). |
| POST | `/seo/sites/{site}/keyword-map/version` | Start a new dated version as a copy of the current map (throttled 10/min). |
| POST | `/seo/sites/{site}/keyword-map/fill` | Fill volume, difficulty and CPC on the current map from keyword data already bought. Spends nothing. |
| GET | `/seo/sites/{site}/keyword-map/rows/new` | Form to add a page to the current map. |
| POST | `/seo/sites/{site}/keyword-map/rows` | Add a page to the current map. |
| GET | `/seo/sites/{site}/keyword-map/rows/{row}/edit` | Form to edit one row of the current map. |
| PUT | `/seo/sites/{site}/keyword-map/rows/{row}` | Save a row. Refused if the row changed since the form was loaded, or if the map is an older version. |
| GET | `/seo/sites/{site}/keyword-map/{map}/download` | Download one map version as CSV. |
| GET | `/seo/sites/{site}/research` | Research: ranking-keyword counts for the client and its named competitors, discovered competitors, the keyword gap, the client's top keywords and stored idea lists. Stored data only. |
| GET | `/seo/sites/{site}/research/keywords` | Every stored ranked keyword for the client or a competitor (`?domain=`), with filters for position, text, ranking page and volume, sorted and paged. Stored data only. |
| GET | `/seo/sites/{site}/research/gap` | One keyword gap group (`?group=` missing, untapped, weak, strong, shared or unique), with the client's position beside each competitor's and filters for text and volume. Stored data only. |
| POST | `/seo/sites/{site}/research/buy` | Buy a ranking-keyword count, a ranked-keyword list or a competitor discovery for the client or one of its named competitors, inside the research cap (throttled 20/min). |
| GET | `/seo/sites/{site}/keywords` | Keywords: a lookup form, a keyword ideas form and the idea lists bought for this client (`?list=` opens one). |
| POST | `/seo/sites/{site}/keywords/lookup` | Show stored volume, difficulty, CPC and intent for a pasted list and price the keywords with no stored figures. Spends nothing (throttled 30/min). |
| POST | `/seo/sites/{site}/keywords/buy` | Buy figures for the keywords in the list that have none stored, inside the keywords cap (throttled 10/min). |
| POST | `/seo/sites/{site}/keywords/ideas` | Buy a keyword idea list from seed keywords, inside the research cap (throttled 10/min). |
| GET | `/seo/sites/{site}/ai-visibility` | AI visibility: per engine, how many of the client's prompts mentioned or cited it in the latest round, competitors on the same prompts, each prompt's latest result, the trend by week, and the stored answers for one prompt (`?prompt=`). Stored data only. |
| POST | `/seo/sites/{site}/ai-visibility` | Track prompts, one per line (throttled 20/min). Needs an SEO profile. |
| PATCH | `/seo/sites/{site}/ai-visibility/{prompt}` | Pause or resume a prompt. History is kept. |
| DELETE | `/seo/sites/{site}/ai-visibility/{prompt}` | Admin. Delete a prompt and its stored answers. |
| GET | `/seo/sites/{site}/backlinks` | Backlinks: totals for the client and its named competitors, the domains linking to the client (`?show=` all, new, lost or high_spam; `?contains=`), and the backlink gap. Stored data only. |
| POST | `/seo/sites/{site}/backlinks/buy` | Buy backlink totals, the client's referring domains or the gap against a named competitor, inside the backlinks cap (throttled 20/min). |
| GET | `/seo/sites/{site}/site-audit` | Site audit: the latest crawl (or `?crawl=` for an older one) as issues with severity and fix, the change since the crawl before, the pages behind one issue (`?issue=`) and the crawl history. Stored data only. |
| POST | `/seo/sites/{site}/site-audit/run` | Start a crawl of the site now, inside the site audit cap. Refused while one is running (throttled 6/min). |
| GET | `/seo/sites/{site}/page-audit` | Page audit: a form and the latest audit of each page audited on this site. |
| POST | `/seo/sites/{site}/page-audit` | Audit up to 5 pages on the site's own domain. Free (throttled 12/min). |
| PUT | `/seo/rank-tracking` | Admin. Set how often (daily or weekly) and how deep (top 10 to 100) ranks are checked. |
| PUT | `/seo/site-audit` | Admin. Set how often sites are crawled (off, weekly, monthly), the page cap per crawl and whether JavaScript is run. |
| PUT | `/seo/ai-visibility` | Admin. Set how often prompts are asked (off, weekly, daily) and of which AI engines. |
| GET | `/seo/settings` | Admin. Google connection status, redirect URI to register, sync settings. |
| POST | `/seo/settings` | Admin. Save the login hint, final-after days and AI referrer pattern. |
| GET | `/seo/google/connect` | Admin. Start the Google OAuth consent (offline, read-only Search Console and Analytics). |
| GET | `/seo/google/callback` | Admin. Google OAuth redirect URI; register it on the OAuth client. |
| POST | `/seo/google/disconnect` | Admin. Revoke the token at Google and delete the connection; stored data is kept. |
| POST | `/seo/google/test` | Admin. One `sites.list` call with the cached token (throttled 10/min). |

## Setup

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/setup` | **admin** | Fleet integrations setup and onboarding dashboard. |
| GET | `/setup/configure` | **admin** | Optional standalone service configuration screen. |
| POST | `/setup/configure` | **admin** | Save credentials entered on the standalone configuration screen. |
| GET | `/setup/modules` | **admin** | `SetupController@step1` |
| PATCH | `/setup/modules` | **admin** | `SetupController@step1Save` |
| GET | `/setup/step-1` | **admin** | `SetupController@step1` |
| POST | `/setup/step-1` | **admin** | `SetupController@step1Save` |
| POST | `/setup/toggle` | **admin** | `SetupController@toggleService` |

## Settings

| Method | Path | Access | Purpose / handler |
|---|---|---|---|
| GET | `/settings` | operator | Settings & Operations Hub — 4-quadrant operations command center with real-time tool search. See [Features → Settings Hub](/docs/features/settings-hub). |
| POST | `/settings/appearance` | operator | `AppearanceSettingsController@update` |
| GET | `/settings/backup-relay` | operator | `BackupRelaySettingsController@index` |
| PATCH | `/settings/backup-relay` | **admin** | `BackupRelaySettingsController@update` |
| POST | `/settings/backup-relay/run-now` | **admin** | `BackupRelaySettingsController@runNow` |
| GET | `/settings/backup-relay/sites/{site}/archives` | operator | `BackupRelaySettingsController@archives` |
| GET | `/settings/backup-relay/sites/{site}/download` | **admin** | `BackupRelaySettingsController@download` |
| GET | `/settings/bill-com` | operator | `BillComSettingsController@index` |
| POST | `/settings/bill-com/run-care-plan-sync` | **admin** | `BillComSettingsController@runCarePlanSync` |
| POST | `/settings/bill-com/run-customer-sync` | **admin** | `BillComSettingsController@runCustomerSync` |
| GET | `/settings/capacity` | operator | Redirects to `capacity.settings` — legacy-alias route, same shape as other `/settings/*` redirects. |
| GET | `/settings/care-plans` | operator | `CarePlanSettingsController@index` |
| PATCH | `/settings/care-plans` | **admin** | `CarePlanSettingsController@update` |
| GET | `/settings/companion` | operator | `CompanionSettingsController@index` |
| PATCH/POST | `/settings/companion` | **admin** | `CompanionSettingsController@update` |
| POST | `/settings/companion/logo` | **admin** | `CompanionSettingsController@uploadLogo` |
| GET | `/settings/companion/preview` | operator | `CompanionSettingsController@preview` |
| POST | `/settings/companion/reset` | **admin** | `CompanionSettingsController@reset` |
| POST | `/settings/companion/reset-email` | **admin** | `CompanionSettingsController@resetEmail` |
| POST | `/settings/companion/reset-renegade` | **admin** | `CompanionSettingsController@resetRenegade` |
| POST | `/settings/companion/reset-reports` | **admin** | `CompanionSettingsController@resetReports` |
| POST | `/settings/companion/sync` | **admin** | `CompanionSettingsController@sync` |
| POST | `/settings/companion/test-email` | **admin** | `CompanionSettingsController@sendTestEmail` |
| GET | `/settings/diagnostics` | operator | System diagnostics dashboard. |
| GET | `/settings/exploit-shield` | operator | `ExploitShieldSettingsController@index` |
| PATCH | `/settings/exploit-shield` | **admin** | `ExploitShieldSettingsController@update` |
| GET | `/settings/exploit-shield/lookup/{ip}` | operator | `ExploitShieldSettingsController@lookupIp` |
| POST | `/settings/exploit-shield/prune` | **admin** | `ExploitShieldSettingsController@prune` |
| POST | `/settings/exploit-shield/scan` | **admin** | `ExploitShieldSettingsController@scan` |
| POST | `/settings/exploit-shield/servers/{server}/toggle` | **admin** | `ExploitShieldSettingsController@toggleServer` |
| POST | `/settings/exploit-shield/toggle-ban/{blockedIp}` | **admin** | `ExploitShieldSettingsController@toggleBan` |
| POST | `/settings/exploit-shield/unban/{blockedIp}` | **admin** | `ExploitShieldSettingsController@unban` |
| GET | `/settings/gatekeeper` | operator | `GatekeeperSettingsController@index` |
| PATCH | `/settings/gatekeeper` | **admin** | `GatekeeperSettingsController@update` |
| POST | `/settings/gatekeeper/sync` | **admin** | `GatekeeperSettingsController@syncNow` |
| GET | `/settings/ingest` | operator | `IngestSettingsController@index` |
| PATCH | `/settings/ingest` | **admin** | `IngestSettingsController@update` |
| POST | `/settings/ingest/prune-now` | **admin** | Start `clockwork:prune-threat-logs` in the background. |
| POST | `/settings/ingest/rebuild-partitions` | **admin** | Start `clockwork:rebuild-threat-logs-partitions` in the background. |
| PATCH | `/settings/ingest/retention` | **admin** | Days/weeks window for raw `threat_logs` (default 30 days). |
| POST | `/settings/ingest/run-now` | operator | `IngestSettingsController@runNow` |
| GET | `/settings/integrations` | **admin** | `IntegrationCredentialsController@index` |
| PATCH | `/settings/integrations` | **admin** | `IntegrationCredentialsController@update` |
| POST | `/settings/integrations/{integration}/test` | **admin** | Runs that integration's diagnostics check on demand and flashes the result. |
| POST | `/settings/integrations/{service}/credentials/{field}/remove` | **admin** | Remove an API key/credential from the root .env file. |
| POST | `/settings/integrations/{service}/import-instance` | **admin** | `ServiceApiLimitsController@importInstance` |
| GET | `/settings/integrations/{service}/limits` | **admin** | Dedicated vendor rate limits, telemetry impact, connection tunables, and .env credentials. |
| PATCH | `/settings/integrations/{service}/limits` | **admin** | Save operator connection tunables and write API credentials directly to .env. |
| POST | `/settings/integrations/{service}/limits/reset` | **admin** | Reset service connection tunables back to recommended vendor defaults. |
| POST | `/settings/integrations/{service}/reconcile` | **admin** | `ServiceApiLimitsController@reconcile` |
| GET | `/settings/maintenance` | operator | DB size, telemetry switch; the backup download is admin-only. |
| GET | `/settings/maintenance/backup` | **admin** | Streams a gzipped `mysqldump` of Clockwork Control's own database straight to the browser (no temp file on the server). Contains every encrypted column ciphertext — SSH keys, per-site DB creds, Companion secrets — decryptable only by pairing the dump with `APP_KEY`. Treat downloaded copies with the same care as `.env`. |
| PATCH | `/settings/maintenance/telemetry` | **admin** | `MaintenanceController@updateTelemetry` |
| POST | `/settings/maintenance/telemetry/send-now` | **admin** | `MaintenanceController@sendTelemetryNow` |
| GET | `/settings/mattermost` | operator | `MattermostSettingsController@index` |
| PATCH | `/settings/mattermost/events/{key}` | **admin** | `MattermostSettingsController@toggleEvent` |
| GET | `/settings/modules` | operator | Module Directory — browses the official + community module catalog (`Modules\Core\ModuleDirectoryClient`, cached feed from `clockworkcontrol.com/api/modules.json`). See [Features → Module Directory](/docs/features/module-directory). |
| POST | `/settings/modules/refresh` | operator | Force-refresh the module feed, bypassing the cache. |
| POST | `/settings/modules/toggle` | **admin** | Enable or disable an installed module on-the-fly. |
| GET | `/settings/notifications` | operator | `NotificationSettingsController@index` |
| POST | `/settings/notifications/recipients` | **admin** | `NotificationSettingsController@storeRecipient` |
| PATCH | `/settings/notifications/recipients/{recipient}` | **admin** | `NotificationSettingsController@updateRecipient` |
| DELETE | `/settings/notifications/recipients/{recipient}` | **admin** | `NotificationSettingsController@destroyRecipient` |
| POST | `/settings/notifications/recipients/{recipient}/test` | **admin**, 6/min | `NotificationSettingsController@testRecipient` |
| POST | `/settings/notifications/recipients/{recipient}/windows` | **admin** | `NotificationSettingsController@storeOffWindow` |
| PATCH | `/settings/notifications/windows/{window}` | **admin** | `NotificationSettingsController@updateOffWindow` |
| DELETE | `/settings/notifications/windows/{window}` | **admin** | `NotificationSettingsController@destroyOffWindow` |
| GET | `/settings/scheduled-jobs` | operator | `ScheduledJobsController@index` |
| POST | `/settings/scheduled-jobs/run` | **admin** | `ScheduledJobsController@run` |
| GET | `/settings/security-scans` | operator | `SecurityScansSettingsController@index` |
| PATCH | `/settings/security-scans` | **admin** | `SecurityScansSettingsController@update` |
| POST | `/settings/security-scans/run-now` | operator | `SecurityScansSettingsController@runNow` |
| GET | `/settings/slack` | operator | `SlackSettingsController@index` |
| PATCH | `/settings/slack/events/{key}` | **admin** | `SlackSettingsController@toggleEvent` |
| GET | `/settings/tags` | operator | `TagsController@index` |
| POST | `/settings/tags` | operator | `TagsController@store` |
| PATCH | `/settings/tags/{tag}` | **admin** | `TagsController@update` |
| DELETE | `/settings/tags/{tag}` | **admin** | `TagsController@destroy` |
| GET | `/settings/updates` | operator | Clockwork Control's own self-update hub — checks the GitHub Releases API for a newer Core version, shows the Companion fleet-rollout breakdown, and links to the module catalog. Not to be confused with the fleet-wide `/updates` page (client WordPress sites) — see [Features → System updates](/docs/features/system-updates). |
| POST | `/settings/updates/apply` | **admin** | Self-update to the release version the page displayed (posted with the form). Holds a lock, fast-forwards to that release tag, migrates, and rolls back migrations + code consistently on failure. See [Features → System updates](/docs/features/system-updates). |
| POST | `/settings/updates/check` | operator | Force a fresh check against the upstream release channel, bypassing the 12h cache. |
| GET | `/settings/users` | **admin** | `UsersSettingsController@index` |
| POST | `/settings/users` | **admin** | `UsersSettingsController@store` |
| DELETE | `/settings/users/{user}` | **admin** | `UsersSettingsController@destroy` |
| PATCH | `/settings/users/{user}/password` | **admin** | `UsersSettingsController@updatePassword` |
| PATCH | `/settings/users/{user}/restore` | **admin** | `UsersSettingsController@restore` |
| PATCH | `/settings/users/{user}/revoke` | **admin** | `UsersSettingsController@revoke` |
| GET | `/settings/weird-stats` | operator | Pre-warmed threat-log stats. |
| GET | `/settings/wordpress-plugins` | operator | Fleet WP plugin inventory. |
| PATCH | `/settings/wordpress-plugins/protected` | **admin** | `WordPressPluginsController@updateProtectedPlugins` |
