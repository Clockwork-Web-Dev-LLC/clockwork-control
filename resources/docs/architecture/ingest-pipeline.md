---
title: Ingest pipeline
section: Architecture
order: 30
updated: 2026-11-12
author: Aaron Reimann
tags: [architecture, ingest, fail2ban, security, exclusions]
tracks: [app/Services/Llar/**, app/Services/Wordfence/**, app/Services/Logs/**, app/Services/Fail2ban/**, app/Console/Commands/Pull*.php, app/Console/Commands/AutoApproveRepeats.php, app/Console/Commands/ProcessPendingBans.php, app/Http/Controllers/IngestSettingsController.php]
---

How a malicious IP gets from "hit a site once" to "blocked at the firewall on every server in the fleet." Three sources feed one queue feed one ban executor — and the scheduler is the load-bearing thing that makes it all flow.

## The pipeline at a glance

```
       SOURCES                      QUEUE                  EXECUTOR
   ┌──────────────┐
   │ nginx logs   │──┐
   │ (SSH tail)   │  │
   └──────────────┘  │   ┌──────────────┐    ┌────────────────────┐
                     ├──►│ review_queue │───►│ queued_for_ban     │
   ┌──────────────┐  │   └──────────────┘    └────────────────────┘
   │ Gatekeeper   │──┤      ▲                         │
   │ (REST) /     │  │      │                         ▼
   │ DB fallback  │  │      │ auto-approve     ┌──────────────┐
   └──────────────┘  │      │ (≥2 distinct     │ fail2ban-    │
                     │      │  lockouts)       │              │
   ┌──────────────┐  │      │                  │ client banip │
   │ Wordfence    │──┘      │                  │  via SSH     │
   │ DB pull      │         │                  │ (SpinupWP)   │
   └──────────────┘         │                  └──────────────┘
                            │                         │
                       (operator click)               ▼
                                              ┌──────────────┐
                                              │ blocked_ips  │
                                              └──────────────┘
```

## Sources (every 5 / 15 min)

### nginx tailing

`clockwork:tail-nginx-logs` runs every 5 minutes via `App\Services\Logs\NginxLogTailer`.

- Inode + offset state lives in `nginx_log_cursors`. This is what survives `logrotate`. Lose the cursor and you re-ingest from byte 0.
- Caps each pass at 2 MB and trims to the last newline. Without that ceiling, a long quiet period followed by a 50 MB log file would OOM the PHP process.
- Sites in `site_ingest_exclusions` or marked inactive are bypassed, avoiding wasted SSH cycles on decommissioned or unmonitored sites.
- The parser keeps lines whose `remote_user` field contains spaces (they used to be dropped, which could hide a probe).
- Parsed lines land in `threat_logs` (append-only). Exploit Shield reads these for its probe signatures — see [Features → Exploit Shield](/docs/features/exploit-shield). Nightly `clockwork:prune-threat-logs` drops rows older than the window set at `/settings/ingest` (default 30 days, minimum 7). On MySQL that is `DROP PARTITION` after `clockwork:rebuild-threat-logs-partitions`; otherwise chunked DELETE. Daily rollups in `site_traffic_daily` are kept.
- Per-site try/catch: one unreachable server does not fail the whole run. Errors are isolated per site so a temporary connectivity issue on one host does not block log processing for the rest of the fleet. Per-site failures log `tail_nginx_logs.site_failed` at warning level, and the command only reports overall failure when every site in the fleet fails.

### Gatekeeper REST / Wordfence pulls

`clockwork:pull-llar-lockouts` and `clockwork:pull-wordfence-blocks` run every 15 minutes — when the `IngestScheduleGate` says they should.

- **Gatekeeper as the Primary Ingest Engine:** The fleet has moved off Limit Login Attempts Reloaded (LLAR's third-party ads, paid upsells, and panic-inducing "attacks blocked" dashboard graphs frightened clients). On sites where Companion or Renegade advertises the `gatekeeper` (or older `lockouts`) capability, `LlarLockoutPuller` queries the signed HMAC REST route `GET /wp-json/clockwork/v1/lockouts` directly. This is what gives **Pressable** managed-hosting sites lockout monitoring (no direct MySQL access there).
- **Native-table SSH+SQL Fallback:** If the REST call fails and the site has MySQL creds (SpinupWP), the puller reads `<prefix>clockwork_lockouts` directly by running the `mysql` CLI over SSH with a temporary `defaults` file (base64 transport, 600 perms). Sites with neither Companion nor DB creds return nothing. LLAR's own `<prefix>limit_login_lockouts` table and `limit_login_lockouts` option are **no longer read** (removed in 1.10.1); the class and command keep their `llar` names for compatibility.
- **Deduplication & Noise Reduction:** Both source queries return every *currently active* lockout/block on each pull, not just new ones — that's the DB shape, not a bug. To prevent log noise, only genuinely new events log at `info` (an action outside `skipped_active_ban` / `incremented_existing` / `skipped_queued_for_ban`); the "still active, nothing changed" and `filtered_protected` cases log at `debug`.


## Settings page (`/settings/ingest`)

`App\Http\Controllers\IngestSettingsController` drives this page and owns everything the sources above read through `IngestScheduleGate`:

- **`index`** renders the current config (night window, timezone, frequency, per-source enable) from `IngestScheduleGate::currentConfig()`.
- **`update`** (`PATCH /settings/ingest`) writes the shared night window (`start_time`/`end_time`, `HH:MM`), an `always_on` override (bypasses the window entirely while still storing the start/end so toggling back off restores them), `timezone`, a shared `frequency_minutes` (5–1440, default 60 — this is the per-source *cadence* inside the window, separate from the 15-minute scheduler tick that just checks whether it's time yet), and each source's `sources.{llar,wordfence}.enabled` checkbox.
- **`updateRetention`** (`PATCH /settings/ingest/retention`) configures the retention window for raw `threat_logs` (default 30 days, min 7, max 365).
- **`rebuildPartitions`** (`POST /settings/ingest/rebuild-partitions`) and `clockwork:rebuild-threat-logs-partitions` copy the keep window into monthly partitions on MySQL, swap the table, and drop the unpartitioned table so InnoDB disk space is reclaimed. A database migration automatically partitions fresh and small instances, while larger instances can trigger the background rebuild with zero downtime.
- **`runNow`** (`POST /settings/ingest/run-now`) launches `clockwork:pull-llar-lockouts` or `clockwork:pull-wordfence-blocks` immediately via `BackgroundArtisan` (detached, because `Artisan::queue()` still runs in-process under `QUEUE_CONNECTION=sync`), ignoring both the window and the cadence gate — the escape hatch for "I need this data now, not at the next scheduled tick."

The window/cadence/enable state all lives in `app_settings` under `ingest.schedule.*` keys (see [Architecture → Data model](/docs/architecture/data-model)).

### Filter at ingest

Site-reported rows are cleaned first by `App\Services\Fail2ban\SiteReportedIpFilter`: sites aren't trusted input (an old plugin, a misconfigured proxy or a compromised site can report anything), so an `ip` must be a valid, **publicly routable** address — a private or reserved one is a proxy in front of the site, and banning it would cut the site off from its own front end — and at most `CLOCKWORK_BANS_MAX_LOCKOUTS_PER_SITE` rows (default 200) are accepted from one site per pull; the overflow is dropped and logged.

Then `App\Services\Fail2ban\IgnoreIpMatcher` runs on every candidate. It refuses anything in the same list fail2ban's `ignoreip` gets (`IgnoreIpListBuilder`): Cloudflare's published v4 + v6 ranges, every fleet server's own public IP (servers recorded by **DNS name** are resolved, A + AAAA), **Control's own egress IPs** (`CLOCKWORK_CONTROL_EGRESS_IPS` — otherwise anyone who can trip a site's login limiter from Control's address could get Control banned on every port of every server), and loopback. These get dropped and counted as `filtered_protected` in the run summary — they never enter `review_queue`.

This matters because nginx records REMOTE_ADDR, which is the CF edge IP for CF-proxied sites unless the `set_real_ip_from` snippet has been pushed. Without the matcher, we'd be banning Cloudflare and the fleet would 521-flap.

## Queue (the human-in-the-loop step)

Approved sightings land in `review_queue`. Operator goes to `/bans/queue`, scans the list, and clicks Approve or Dismiss. Approve writes the row to `queued_for_ban`.

The auto-approve toggle on `/bans/queue` short-circuits the operator step for IPs with 2+ **distinct lockout events** across the fleet (`ReviewQueueEntry::distinctLockoutEvents()` — the same still-active lockout re-reported on every pull no longer counts twice). `clockwork:auto-approve-repeats` runs every minute and promotes any qualifying IP. Entries are claimed atomically before a ban is issued, so two runs (or a run and an operator click) can't ban the same entry twice. `Settings('auto_approve_repeats_enabled')` gates the command — disabling from the UI makes it a no-op without touching the schedule.

## Executor

`clockwork:process-pending-bans` runs every minute, drains `queued_for_ban` in small batches, and pushes each one via `sudo -n fail2ban-client set clockwork banip <ip>` over SSH. `IgnoreIpMatcher` is checked again — same protected list — so a poisoned queue can't ban CF or a fleet IP.

The actual ban lives in fail2ban's iptables backend. Persistence + TTL + reload-survival are fail2ban's job, not ours. Our `blocked_ips` row mirrors the state for the UI and the audit trail, and records the jail's expiry in `expires_at` on **every** ban — so an IP whose jail ban has lapsed is no longer counted as "already banned" and a returning attacker gets re-banned. Active-ban counts and badges exclude expired rows.

Every real `BlockedIp::create()` — including this batch executor's — also fires `ChatNotifier::ipBlocked()` (Mattermost/Slack, rendering "Decided by: auto" vs. a reviewer name from `decided_by`). It's excluded from the site's `is_inactive` notification gate since a firewall-level block is treated as an active-incident signal, not a routine nag.

## Three things that bite

### The scheduler not running

Without the scheduler running via cron, the entire pipeline drifts. nginx logs accumulate (still ingestable later), Gatekeeper/Wordfence don't pull, the queue stops promoting, and approved bans sit in `queued_for_ban` forever. UI symptoms look like product bugs; the cause is the scheduler. See [Runbooks → Scheduler stuck](/docs/runbooks/scheduler-stuck).

### CF-edge bans on CF-proxied sites

Three layers defend this:

1. **Sweep** — `clockwork:sweep-cf-bans` is a one-shot mass-unban for any historical misattributed CF IPs.
2. **`ignoreip`** baked into every server's fail2ban jail (CF v4 + v6 + fleet IPs + loopback). Refreshed weekly by `clockwork:refresh-fail2ban-ignoreip`.
3. **nginx `set_real_ip_from`** so PHP / LLAR / Wordfence stop seeing CF edges as REMOTE_ADDR. Pushed weekly by `clockwork:refresh-cloudflare-real-ip` — which also bridges the snippet into `sites-enabled/`, because SpinupWP's nginx never loads `conf.d/` and the file alone is inert (see [Integrations → Cloudflare](/docs/integrations/cloudflare)).

All three layers are active across the provisioned fleet. See [Integrations → Cloudflare](/docs/integrations/cloudflare).

### Provisioning is one-time per server

A server can't ban anything until the "Provision fail2ban" button has been clicked once. The provisioner installs fail2ban, writes a filter (with `<HOST>` capture group — required by fail2ban ≥1.0), writes the jail with the live ignoreip list, and grants NOPASSWD via `/etc/sudoers.d/clockwork` for **only** the `fail2ban-client` subcommands Control uses (`status`, `status clockwork`, `reload clockwork`, `get clockwork ignoreip`, `set clockwork banip/unbanip`) — an unrestricted `fail2ban-client` grant is effectively root. Servers provisioned by older versions get the narrowed file the next time provisioning runs.

If provisioning fails halfway and breaks sudo on the box, `clockwork:clean-failed-provision <host>` prints a recovery script you paste into SpinupWP's "Run a Custom Script" feature. See [Integrations → SSH + fail2ban](/docs/integrations/ssh-and-fail2ban).
