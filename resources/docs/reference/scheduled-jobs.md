---
title: Scheduled jobs
section: Reference
order: 30
updated: 2026-11-25
author: Aaron Reimann
tags: [reference, scheduler, cron]
tracks: [routes/console.php, modules/*/src/*ServiceProvider.php]
---

Every artisan command the scheduler runs, in chronological order through a UTC day. The app timezone is UTC (`config/app.php`), so every time below is UTC unless the row says **ET** — those entries are pinned to `America/New_York` with `->timezone()` and move against UTC with daylight saving. `php artisan schedule:list` is the actual source of truth — most entries are declared directly in `routes/console.php`, but as of Phase 7 of the modularization roadmap, a module can contribute its own via a `scheduledTasks()` override on its service provider (`clockwork:import-spinupwp` and the three `clockwork:pressable-*-report` commands below now live in `SpinupWpServiceProvider`/`PressableServiceProvider` this way; `routes/console.php` calls `ModuleRegistry::scheduleAll()` once, at the end, to pull all of them in). Their listed times and behavior are unchanged by the move. The scheduler not running is a load-bearing failure mode — if any of these stop firing, [Runbooks → Scheduler stuck](/docs/runbooks/scheduler-stuck) is your starting point. That runbook covers cron itself dying; for whether a *specific* job is actually succeeding tick-to-tick (not just that cron is alive), see [Scheduled Jobs Dashboard](/docs/features/scheduled-jobs-dashboard) at `/settings/scheduled-jobs`.

Run the scheduler in foreground for development:

```bash
# On Linux, run directly:
php artisan schedule:work

# On macOS with Laravel Herd:
export PATH="$HOME/Library/Application Support/Herd/bin:$PATH"
php artisan schedule:work
```

The scheduler itself is watched by `clockwork:scheduler-heartbeat` (every minute, first): crontab cannot notice its own absence, so the web UI compares the last tick against a 5-minute threshold. The queue worker is monitored separately by `clockwork:ensure-queue-worker` (every 5 min), which kickstarts the worker if it has crashed or been throttled.

## Every minute

| Command | What it does |
|---|---|
| `clockwork:scheduler-heartbeat` | **Must stay first.** Writes `monitoring.scheduler_heartbeat_at`. If that timestamp is older than 5 minutes, the next web request shows a layout banner, counts +1 on Issues, and fires `scheduler_stale` chat once. A never-ticked install is a yellow warning only (no chat, not an Issue). See [Runbooks → Scheduler stuck](/docs/runbooks/scheduler-stuck). |
| `clockwork:process-server-updates` | Drain queued apt-update jobs. Each upgrade runs **detached on the server** (a transient systemd unit, or `setsid`/`nohup`) writing a log and exit-status file; Control polls every `CLOCKWORK_SERVER_UPDATE_POLL_SECONDS` (15) for up to `CLOCKWORK_SERVER_UPDATE_MAX_MINUTES` (45) and reports a job still running then as not finished, not as success. The nginx health check/restart always runs, and a reboot is only scheduled after a successful upgrade. A failure logs `server_update_failed` and pings Mattermost/Slack. |
| `clockwork:process-pending-bans` | Drain `queued_for_ban` → `fail2ban-client banip` over SSH. Small batches; each entry is claimed atomically so two runs can't ban it twice, and the jail's expiry is recorded on the ban. Control's egress IPs (`CLOCKWORK_CONTROL_EGRESS_IPS`) and the fleet's own servers are never banned. |
| `clockwork:auto-approve-repeats` | Promote any IP with 2+ **distinct** lockout events (the same still-active lockout seen on several pulls counts once) to the ban queue. Gated by `auto_approve_repeats_enabled`. |

## Every 5 minutes

| Command | What it does |
|---|---|
| `clockwork:poll-servers` | Cloud-provider metrics → `server_metrics` for every linked server, through whichever provider registered for it (DigitalOcean, Hetzner, Azure, Vultr, Linode, Cloudways). Branches per row on `servers.provider`. Also records the provider's instance state in `servers.provider_state` — off / suspended / locked raises the **Instance Not Running** issue and alerts. Turns a server "red" and triggers AiRemedy spike triage on RED transition or high CPU. |
| `clockwork:watch-server-spikes` | Automated watchdog evaluating CPU, load average, and RAM spikes across all servers (including unlinked VPS via SSH probe); dispatches AiRemedy in Shadow Mode or Auto-Heal (contributed by `AiRemedyServiceProvider`). |
| `clockwork:tail-nginx-logs` | Pull new nginx log lines, inode-tracked to survive logrotate. |
| `clockwork:check-site-uptime` | HTTP probe each monitored site, transition state, fire chat/SMS on transitions. The `*/N` is configurable from `/monitoring/settings` (1/5/10/15). Runs in the background. If a large share of a run's probes fail with no HTTP response, the run is treated as Control's own network problem — no site changes state (see `CLOCKWORK_UPTIME_PROBER_*`). |
| `clockwork:ensure-queue-worker` | Watchdog for the `com.clockwork.queue` launchd service — checks for a live PID and kickstarts the worker if it has crashed. Recovery gap ≤ 5 min. If the kickstart itself fails, alerts Mattermost/Slack — every queued job is stuck at that point. |

## Every 9 minutes

| Command | What it does |
|---|---|
| `clockwork:warm-weird-stats` | Pre-compute the `/settings/weird-stats` cache. Cold compute is ~30s on a 2M-row `threat_logs` window — past PHP-FPM's max_execution_time. |

## Every 15 minutes

| Command | What it does |
|---|---|
| `clockwork:pull-llar-lockouts` | Ingest active login lockouts from Gatekeeper (via Companion HMAC REST) with a direct-DB fallback to the native `clockwork_lockouts` table. Gated by `IngestScheduleGate` (per-source enable + window + cadence). |
| `clockwork:pull-wordfence-blocks` | Same for Wordfence blocks. |
| `clockwork:pull-site-metrics` | Per-site CPU/memory rollups from Companion sites advertising `resource-sampler`. Feeds `/capacity`. Pausable via `monitoring.site_metrics_enabled`. |
| `clockwork:ai-remedy-evaluate-outcomes` | Classifies 60-minute resolution outcomes (`self_resolved`, `human_resolved`, `persisted`, `escalated`, `unknown`) for past AiRemedy incident diagnoses by analyzing `server_metrics`, `site_uptime_events`, and human `action_logs` (contributed by `AiRemedyServiceProvider`). |

## Hourly

| Command | What it does |
|---|---|
| `clockwork:rollup-traffic --backfill=2` | Refresh today's + yesterday's per-site traffic rollups. Day-boundary catch-up is the `--backfill=2`. |
| `clockwork:reap-stale-update-jobs` | Flip Updates-page jobs stuck `running` >10 min to `failed`. A job `pending` >60 min is reaped only when the update queue has made no progress for `CLOCKWORK_UPDATES_STALLED_QUEUE_MINUTES` (30), or (database driver) its queue entry is gone — so the tail of a long serial nightly batch is no longer failed while it waits its turn. Site locks are left to expire on their own. Pings Mattermost/Slack for any reaped nightly-batch row. |
| `clockwork:reap-stale-server-updates` | Same for fleet system-update runs stuck past 2h (web47 once sat "running" for 4 weeks). Now also pings Mattermost/Slack (`server_update_failed`) for every reaped row — no nightly/manual distinction to gate on here, unlike the plugin-update reaper, so it always alerts. |
| `clockwork:ai-remedy-expire-unreviewed` | Marks unreviewed Copilot incidents and held Auto-Heal runs older than 24 hours as `expired`, and fails runs stuck `executing` after a worker crash (contributed by `AiRemedyServiceProvider`). |
| `clockwork:exploit-shield-prune` | Lift Exploit Shield bans whose duration has passed (`ExploitShieldServiceProvider`, background). An IP is released only on servers where no other active ban still covers it, and a row stays active for retry if any server failed, so the firewall and the ban rows stay in step. See [Features → Exploit Shield](/docs/features/exploit-shield). |

## Daily — Bill.com window (01:00 UTC)

| Time | Command | What it does |
|---|---|---|
| 01:00 | `clockwork:sync-bill-customers` | Bill.com customer list + invoice pull → link sites by domain. Gated on `bill_com.enabled`. |
| 01:30 | `clockwork:sync-bill-care-plans` | Flip `care_plan_enabled` based on care-plan-Item invoicing. Respects `care_plan_override`. |

## Daily — nightly auto-updates (ET)

| Time (ET) | Command | What it does |
|---|---|---|
| 01:30 | `clockwork:refresh-companion-snapshot` | Pull `/snapshot` from each Companion-equipped site → cache to `sites.companion_snapshot`. Runs **in the background** (`runInBackground()`, overlap lock 240 min): the fleet refresh takes over an hour and used to hold up every other job due in the same scheduler minute. Chained via `->then()`, which Laravel runs once the background process exits: `clockwork:run-nightly-plugin-updates` fires immediately after this command's process actually exits, not at a fixed clock offset — see the next row. |
| 01:45 | `clockwork:ensure-companion-trust-proxy` | Idempotently inject `CLOCKWORK_COMPANION_TRUST_PROXY` into wp-config.php on care-plan auto-update sites so Companion's rate limiter sees real IPs behind CF. Independently scheduled at a fixed time, not chained — unlike the update loop below, a stale snapshot here just means the constant gets injected a day late, not a silently dropped update. |
| 01:50 | `clockwork:detect-stuck-companion-state` | Fleet-wide sweep for a failed install never retried (>24h) or an installed Companion gone silent (>3 days) — alerts on the transition into and out of "stuck" so unmonitored or failed installs are caught automatically. |
| chained | `clockwork:run-nightly-plugin-updates` | Care-plan auto-update path — queues plugin and theme updates for each opted-in site. Skips sites that are down or in maintenance, and sites whose snapshot is older than `CLOCKWORK_UPDATES_MAX_SNAPSHOT_AGE_HOURS` (6) because tonight's refresh didn't reach them. Per-site opt-out toggle on the site Updates tab. **Not its own `Schedule::command()` entry** — chained via `->then()` off `clockwork:refresh-companion-snapshot` above (`routes/console.php`), ensuring the full snapshot refresh completes across the entire fleet before update queries evaluate candidates. On the DST fall-back night 01:30 ET happens twice and the chain fires twice; the command skips the second run because a fleet-wide nightly batch already exists for that local date (`--force` overrides). |

## Daily — security scan window (02:00 UTC)

| Time | Command | What it does |
|---|---|---|
| 02:00 | `clockwork:scan-sitecheck` | Sucuri SiteCheck remote scan. Care-plan only. (Daily now, not weekly Mon — all care-plan scans match the once-a-day expectation.) |
| 02:15 | `clockwork:check-blacklists` | URLhaus + Spamhaus DBL + optional Google Web Risk (legacy Safe Browsing v4 if the Web Risk key is empty). Hosting-tier: every host-monitored site (`Site::hostMonitored()`), including serverless Pressable / WP Engine / Kinsta / custom sites, which were skipped before 2026-10-15. |
| 02:30 | `clockwork:verify-wp-core-checksums` | `wp core verify-checksums` per site — SSH for SpinupWP, Pressable's async command API for Pressable. Care-plan only. |
| 02:45 | `clockwork:run-companion-malware-scans` | In-WP malware probe (Companion plugin endpoint, SSH wp-cli fallback). Bypasses Cloudflare. Care-plan only. |

## Daily — morning ingest + inventory (03:00 UTC)

| Time | Command | What it does |
|---|---|---|
| 03:00 | `clockwork:sync-allowed-bots` | Refresh the Arcjet bot allowlist into `allowed_bots`. |
| 03:15 | `clockwork:refresh-plugin-vulnerabilities` | Refresh the wpvulnerability.net CVE mirror for every installed plugin slug. Feeds the Issues page's vulnerable-plugin flags. |
| 03:20 | `clockwork:refresh-cisa-kev` | Sync the CISA Known Exploited Vulnerabilities catalog (JSON feed) into `cisa_kev_entries` for actively exploited CVE badging. |
| hourly :30 | `clockwork:import-spinupwp` | Idempotent server + site import. Refreshes cert dates. Hourly (`SpinupWpServiceProvider`) so new, deleted and moved sites show up within the hour; the 03:30 run is the one the daily jobs below rely on. |
| hourly :32 | `clockwork:import-turnkeywp` | Idempotent TurnkeyWP server + site import (`TurnkeyWpServiceProvider`). Runs after the SpinupWP import so a site released by SpinupWP is adopted before `find-orphan-sites`. |
| hourly :35 | `clockwork:find-orphan-sites` | Reclassify sites whose SpinupWP linkage was lost. Hourly (`SpinupWpServiceProvider`), 5 minutes after each SpinupWP import. |
| 03:40 | `clockwork:import-gridpane` | Idempotent GridPane server + site import (`GridPaneServiceProvider`). |
| 03:45 | `clockwork:reconcile-provider` | Link servers import-spinupwp couldn't IP-cross-reference (manual adds, unknown-to-SpinupWP boxes). |
| 03:50 | `clockwork:refresh-companion-snapshot --pending-updates-only` | Closes the SpinupWP/Companion snapshot gap: `import-spinupwp` (03:30) marks `wp_plugin_updates=true` for sites that have new updates, but the full snapshot refresh (01:30 ET) already ran using Companion's pre-update cached state. This targeted re-pull refreshes only sites flagged pending so the Updates page sees fresh data without requiring a full fleet refresh. |
| 04:00 | `clockwork:check-ssl-certs` | Per-site SSL state + Mattermost transitions. |
| 04:15 | `clockwork:poll-system-updates` | SSH `apt-check` + `reboot-required.pkgs` + `apt list --upgradable` → `server_update_snapshots`. Runs against (a) SpinupWP-managed servers SpinupWP flagged with `upgrade_required=true`, and (b) every non-SpinupWP-managed server unconditionally, since nothing else sets that flag for GridPane/Hetzner/custom-VPS boxes. See the weekly `--all` sweep below, now a safety net rather than the primary mechanism for non-SpinupWP servers. |
| 04:30 | `clockwork:prune-server-metrics` | Drop `server_metrics` rows older than 90 days. |
| 04:30 | `clockwork:backup-relay-run --direct-only` | External-agent mode only (`BackupRelayServiceProvider`): backs up the sites the droplet can't reach, which are unhosted/custom sites where Companion uploads straight to S3. Like any sweep, it skips a site that's mid-restore or already running Backup Now. It writes no `backup_relay_runs` row, so failures are posted to chat. See [Features → Backup relay](/docs/features/backup-relay). |
| 04:31 | `clockwork:prune-scheduled-job-runs` | Drop `scheduled_job_runs` rows older than the retention window (default 30 days, `CLOCKWORK_SCHEDULED_JOBS_RETENTION_DAYS`). Keeps [Settings → Scheduled Jobs](/docs/features/scheduled-jobs-dashboard) bounded. |
| 04:32 | `clockwork:prune-threat-logs` | Drop `threat_logs` older than the `/settings/ingest` window (default 30 days). `DROP PARTITION` on monthly MySQL partitions, else chunked DELETE. `withoutOverlapping(240)`, `runInBackground()`. |
| 04:33 | `clockwork:prune-expired-bans` | Mark active bans older than the ban retention window as unbanned, keeping the active firewall list bounded. Default 12 months; 0 keeps bans indefinitely. (Bans past their own `expires_at` already stop counting as active everywhere.) |
| 04:45 | `clockwork:run-performance-scans --strategy=mobile --weekly-rotation` | Lighthouse run for tonight's 1/7th of the care-plan fleet, leaving out Pressable sites (read nightly at 05:05/05:15 instead). GTmetrix primary, PSI fallback. Each site gets one scan per week. Scheduled at 04:45 to land just after GTmetrix's daily credit refill (credits don't bank). `--strategy` is display-only on GTmetrix's tier; kept for row continuity. |
| 04:45 | `clockwork:capture-site-screenshots` | Refresh each site's homepage screenshot via Automattic's mShots service, feeding the visual fleet grid view. `withoutOverlapping(30)`, `runInBackground()`. |
| 04:45 | `clockwork:detect-wp-plugins` | SSH wp-cli probe for active LLAR/Wordfence per WP site. |
| 04:45 | `clockwork:pressable-traffic-report` | Pressable's daily traffic from its metrics API, via `PressableServiceProvider::scheduledTasks()`. Writes the days Pressable returned into `site_traffic_daily` for every Pressable site, then pushes the 30-day chart to sites whose Companion supports it. Runs before the 06:00 client reports, which read those rows, so the last day of the month is complete. |
| 04:50 | `clockwork:detect-contact-forms` | Companion-aware contact-form detection. |
| 04:55 | `clockwork:sync-companion-form-subscriptions` | Reconcile client-picked form-test subscriptions (Companion wp-admin Forms tab) into `contact_form_tests`. Slots between detect (04:50) and test (06:00). |
| 04:58 | `clockwork:backup-relay-run` (or `clockwork:push-backup-relay-targets`) | Off-host archival to S3 Glacier IR. Per-site cadence (`sites.backup_relay_frequency`) is honoured in in-repo mode; custom/unhosted sites default to daily. `--force` / Backup Now skips the interval. External-agent mode writes `targets.json` instead, leaving out direct-to-S3 (Companion) sites, which the 04:30 `--direct-only` pass covers. See [Features → Backup relay](/docs/features/backup-relay). |
| 05:00 | `clockwork:check-cloudflare` | Per-site CF detection. (Promoted from weekly to daily — CF state changes too often to wait a week.) |
| 05:05 / 05:15 | `clockwork:run-performance-scans --strategy=mobile --host-reports` / `--strategy=desktop --host-reports` | Reads Pressable's own Lighthouse report for every Pressable care-plan site (free; unchanged reports skipped), so a new monthly report lands within a day. |
| 05:10 | `clockwork:refresh-runtime-eol` | Pull PHP and WordPress release lifecycle tables from endoflife.date into `app_settings` for the Capacity dashboard and site widgets. |
| 05:30 | `clockwork:record-site-backups` | Record each active site's backups from its real source into `site_backups`: the Pressable API, SpinupWP's Spaces bucket, or our S3 archives for unhosted sites. Also writes one `site_backup_checks` row per site saying whether the read worked. Feeds the client-report Backups section. The run shows as failed if any site couldn't be read. See [Features → Client reports](/docs/features/client-reports). |

## Daily — Companion + form-tests (06:00 UTC)

| Time | Command | What it does |
|---|---|---|
| 06:00 | `clockwork:test-contact-forms` | Run scheduled contact form tests per site. |
| 06:00 | `clockwork:send-client-reports` | Compile and email due client reports for the previous calendar month, via `ClientReportsServiceProvider::scheduledTasks()`. Care-plan sites only. A report with something to review first is held as a draft instead of sent. See [Features → Client reports](/docs/features/client-reports). |
| 06:05 | `clockwork:check-domain-expirations` | Poll ICANN RDAP registry APIs for domain expiration dates and registrar data. Weekly cadence for green sites, daily for yellow/red. |
| 06:15 (ET) | `clockwork:nightly-update-summary` | Email summary of the previous night's auto-update run. |
| 06:25 | `clockwork:refresh-companion-capabilities` | Re-pull `companion_capabilities` per site. Diff-aware. |
| 06:30 | `clockwork:push-companion-backups` | Fetch SpinupWP backup config + DO Spaces history → POST to each Companion site. |
| 06:32 | `clockwork:pressable-backups-report` | Pressable counterpart — pulls real backup run history straight from Pressable's `/backups` API (no separate inventory-import dependency, unlike the SpinupWP version). |
| 06:35 | `clockwork:push-companion-traffic` | Push yesterday's traffic rollup to each Companion-equipped site. |
| 06:39 | `clockwork:pressable-security-summary-report` | Pressable-only: known plugin/theme vulnerabilities + Defensive Mode status. No SpinupWP equivalent — pure additional capability, not a parity fix. |
| 06:40 | `clockwork:push-gatekeeper-settings` | Daily catch-up sync for Gatekeeper login lockout settings. Pushes policy defaults and site overrides to Companion and Renegade across the fleet. Names every site it skips because its Companion doesn't advertise the `gatekeeper` capability. |
| 06:40 | `clockwork:pull-backup-relay-report` | External-agent mode only: reads the backup-relay droplet's last run summary back from S3 and records it into `backup_relay_runs`. Also alerts if no run has completed within 6 days. See [Features → Backup relay](/docs/features/backup-relay). |
| 06:45 | `clockwork:detect-login-protection-loss` | Alerts (`login_protection_lost` / `login_protection_restored`) when a site meant to run Gatekeeper has no login limiter at all — usually a Companion release without the `gatekeeper` capability. State on `sites.login_protection_lost_at`; alerts only on change. Also feeds the **Login Protection Lost** issue. The first run alerts once for every site already in that state. |
| 06:30 **ET** | `clockwork:push-update-exceptions` | Daily catch-up sync for update exceptions (paused auto-updates) to Companion and Renegade. Pinned to 06:30 America/New_York (after the nightly run's 06:00 ET window) and backgrounded; it used to run at 06:45 UTC, which DST could slide into the middle of the update run. |
| 07:15 | `clockwork:check-robots-txt` | Check root `/robots.txt` across monitored sites to detect accidental crawler disallow directives. |
| 08:10 | `clockwork:seo-sync-google` | Search Console and GA4 sync for every enabled SEO profile (SEO clients and sites that only have Google data for their client report), via `SeoServiceProvider::scheduledTasks()`. After midnight Pacific, so yesterday's Search Console day has closed. Re-pulls the last 5 days and every month not yet final (month end + 5 days). Runs only once Google was connected on `/seo/settings`; a revoked connection still runs and exits failed so it shows here. See [Features → SEO module](/docs/features/seo#search-console-and-ga4-sync). |
| hourly at :20 | `clockwork:seo-track-ranks` | Rank tracking: stores finished rank checks and queues the due ones. Only runs when a DataForSEO login is set and at least one keyword is tracked. |
| hourly at :35 | `clockwork:seo-track-ai` | AI visibility: stores finished AI answers and queues the due prompts (weekly by default). Only runs when a DataForSEO login is set and at least one prompt is tracked. |
| hourly at :50 | `clockwork:seo-site-audit` | Site audit: stores finished crawls and starts the due ones (monthly by default). Only runs when a DataForSEO login is set. |
| 6th of the month, 08:40 | `clockwork:seo-snapshot-domains` | Ranking-keyword counts for every SEO client and its named competitors. Only runs when a DataForSEO login is set. |
| 7th of the month, 08:50 | `clockwork:seo-snapshot-backlinks` | Backlink totals for every SEO client and its named competitors, and each client's referring domains. Only runs when a DataForSEO login is set. |
| 09:00 | `clockwork:feedback-prompt` | Compile approved feedback into a master Claude implementation prompt at `storage/app/prompts/latest-feedback-prompt.md`, via `FeedbackServiceProvider::scheduledTasks()`. |


## Weekly

| Day / time | Command | What it does |
|---|---|---|
| Sun 05:15 | `clockwork:cleanup-spam-comments` | Purge stale spam and trash comments across Companion-equipped sites, via `CommentModerationServiceProvider::scheduledTasks()`. |
| Sun 05:30 | `clockwork:collect-field-metrics` | Query Google Chrome UX Report (CrUX) API for 28-day rolling real-user Core Web Vitals (LCP, INP, CLS, FCP, TTFB) for care-plan sites. |
| Sun 05:30 | `clockwork:refresh-fail2ban-ignoreip` | Refresh CF ranges + fleet IPs in every server's jail. |
| Sun 05:30 | `clockwork:scan-wp7-truncation --repair` | Sweep + auto-repair WP 7.0 upgrades that left `wp-includes/php-ai-client/` files with truncated names. |
| Sun 05:45 | `clockwork:refresh-cloudflare-real-ip` | Push the nginx CF-Connecting-IP snippet **and its sites-enabled bridge** — the conf.d file alone is inert on SpinupWP boxes. See [Integrations → Cloudflare](/docs/integrations/cloudflare). |
| Mon 03:30 | `clockwork:refresh-closed-plugins` | Check WordPress.org plugin directory status for closed/zombieware plugins across unique fleet slugs. Surfaced on `/issues`. |
| Mon 04:00 | `clockwork:check-email-auth` | Inspect SPF 10-lookup limits, loop detection, DMARC policies, and DKIM selector probing via DNS-over-HTTPS across unique client apex domains, via `EmailAuthServiceProvider::scheduledTasks()`. |
| Mon 04:30 | `clockwork:poll-system-updates --all` | Full-fleet apt-update sweep, bypassing the daily job's `upgrade_required` gate entirely. Now a safety net for SpinupWP servers whose mirrored flag is stale or wrong — the daily job above already polls non-SpinupWP-managed servers unconditionally, so this sweep is no longer their only path to being polled. |
| Mon 06:00 | `clockwork:composer-audit` | Composer dependency vulnerability scan. |
| Mon 06:15 | `clockwork:send-telemetry` | Anonymous usage report to the project maintainer. On by default (`CLOCKWORK_TELEMETRY_ENABLED=true`); disable in Settings → Maintenance or via env. See [Reference → env vars](/docs/reference/env-vars). |
| Mon 06:30 | `clockwork:security-check --ssh --quiet-ok` | System security audit. |
| Mon 06:50 | `clockwork:push-companion-branding --verify` | Weekly white-label self-heal: read each Companion/Renegade site's live branding, re-push only where it drifted, read back to confirm; unreachable sites reported. See [Features → Companion branding](/docs/features/companion-branding). |

## Monthly

(none currently scheduled)

## Deliberately not scheduled

`clockwork:import-pressable` and `clockwork:install-companion-pressable` are manual-only today — Pressable site inventory doesn't churn enough yet to need a daily re-import, and Companion rollout to new Pressable sites is still a deliberate per-site/batch step, not a fleet-wide cron. See [Integrations → Pressable](/docs/integrations/pressable).
