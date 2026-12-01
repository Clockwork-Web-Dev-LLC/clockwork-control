---
title: Uptime monitoring
section: Features
order: 30
updated: 2026-12-01
author: Aaron Reimann
tags: [monitoring, uptime, alerts, hosting, pressable, slack, twilio, subscribers]
tracks: [app/Services/Uptime/**, app/Support/Monitoring/**, app/Http/Controllers/MonitoringController.php, app/Http/Controllers/SitesController.php, app/Console/Commands/CheckSiteUptime.php, app/Services/Twilio/OnCallResolver.php, app/Mail/SiteDownClientMail.php, app/Mail/SiteUpClientMail.php, modules/SiteMaintenance/src/Http/Controllers/SiteMaintenanceController.php]
---

Every site we host gets probed every 5 minutes — SpinupWP or Pressable, doesn't matter, it's a plain HTTP probe against the public URL either way (`Site::hostMonitored()` is the scope covering both). If a site stops answering for two probes in a row, you get a chat alert. When it recovers, you get another alert. That's the whole feature in one sentence — the rest is detail.

Monitoring queries use `Site::hostMonitored()` across the fleet, ensuring both server-hosted sites (SpinupWP, Cloudways) and serverless managed hosts (Pressable) are monitored and visible in status views.

## Where to look

- **`/monitoring`** — fleet-wide status board. Big "ALL UP" / "X DOWN" / "X EXCUSED" hero, currently-up/currently-down counts, fleet-wide average uptime headline cards for both **7d** and **30d** (`MonitoringController::index()` computes `avg7d`/`avg30d` from `UptimeStatsCalculator::bulkUptime()`), a per-site table with uptime % over 24h / 7d / 30d, and a latest-events feed. **Re-probe all sites** (`POST /monitoring/refresh`) launches `clockwork:check-site-uptime` in the background (~2–3 min for ~150 sites) — it does not run inside the HTTP request.
- **`/monitoring/settings`** — global probe interval (1 / 5 / 10 / 15 min), failure threshold (1–6 failures), and the domain ignore list (wildcard patterns like `*.mystagingwebsite.com`). Changes here apply to every monitored site.
- **`/sites/<id>/overview`** — the Status card on the per-site Overview tab. Shows current state plus how long it's been that way.
- **`/sites/<id>?tab=settings`** — Alert Subscribers (Card 6) lets you attach client contacts to this site and configure whether they receive SMS, Email, or both.
- **`/settings/notifications`** — global notifications hub managing the internal Team On-Call rotation and the fleet-wide directory of Client Alert Contacts.
- **Companion → `Clockwork → Uptime`** (the top-level **Clockwork** menu in wp-admin; the menu title can be white-labelled) — the client-visible version. Same data, friendlier copy. Clients see this in their wp-admin.

## What "down" means

A site is **up** if it responds with HTTP 2xx or 3xx within 10 seconds — or if it returns a 401 with `WWW-Authenticate` or a WAF/CDN 403, i.e. alive but auth-protected (see below). A 429, or a plain web-server 403, is **probe blocked** (neither up nor down). Anything else is **down**:

- HTTP 5xx
- HTTP 4xx other than 401 (with `WWW-Authenticate`), 403, and 429 (see the carve-outs below)
- Connection refused, DNS failure, TLS handshake failure
- Request timeout
- HTTP 200/3xx whose body is a white screen (under 50 visible characters after tag-stripping, in the first 64 KB) or carries a real error page (`HomepageBodyCheck`). Signatures are matched by the shape of real error output, not the words alone: a PHP fatal or parse error (memory-exhausted and time-limit fatals included) needs PHP's own trailer (`in /path/file.php on line N`, `file.php:N` or a `Stack trace:`), and WordPress's "There has been a critical error" counts only on a `wp_die()` error page or a page with almost no other text. So a homepage listing a blog post *about* those errors is no longer reported down. Optional per-site `uptime_require_keyword` on the site Settings tab also fails a 200 that does not contain that string. Sites that are *legitimately* near-empty or odd on a logged-out GET (parked static HTML, a JS-rendered SPA shell, a gated/private homepage) can set `uptime_skip_body_check` on the same Settings tab, which skips **both** the length check and the error signatures; only the required keyword still applies. The probe does not issue a second HTTP request — it inspects the body already fetched. At most 2 MB of the body is kept in memory (`CLOCKWORK_UPTIME_MAX_BODY_BYTES`); the rest is read and thrown away, so one site streaming a huge page can't exhaust memory and stop every later probe. A required keyword has to appear within that much.

A site has to fail **two probes in a row** (about 10 minutes at the default cadence) before it transitions to `down` and fires the Mattermost alert. Recovery is instant — the moment the next probe succeeds, we transition back to `up` and fire the recovery alert.

The 2-failure threshold is the de-jitter logic. A single bad probe (CF blip, momentary network flicker) won't fire an alert.

## When the prober itself is offline

Probes run from Control's own host, so if *its* internet or DNS drops, every site looks down at once. `ProberNetworkGuard` (in `clockwork:check-site-uptime`) holds back every probe that got **no HTTP answer at all** (timeout, DNS failure, refused, TLS) until the run is over, then decides whether to trust them:

- if at least half of the run's probes failed that way (`CLOCKWORK_UPTIME_PROBER_FAILURE_RATIO`, default `0.5`) **and** at least 5 sites did (`CLOCKWORK_UPTIME_PROBER_FAILURE_MIN_SITES`), or
- if you've listed control URLs outside the fleet (`CLOCKWORK_UPTIME_CONTROL_URLS`, comma-separated, empty by default) and none of them answers either,

the run is **inconclusive**: those failures change no site state, and instead of a down alert, SSH diagnosis, AI triage and a permanent downtime row per site, ops get one ":warning: Uptime prober network problem" chat notice (at most one per `CLOCKWORK_UPTIME_PROBER_NOTICE_THROTTLE_MINUTES`, default 60). Probes that did get an HTTP answer in that run count as usual.

Probe connections are also pinned to the IP addresses `SsrfGuard` checked, so a DNS answer that changes between the check and the request can't point the probe somewhere else.

## Outage fault attribution & SLA exemption ("Not Our Fault" / Client DNS)

When a client changes their DNS without telling the agency, lets their domain registration expire, or an upstream third-party service fails, the site becomes unreachable. While the site is technically down, the downtime is outside agency control and should not penalize the agency's uptime rating or SLA records.

Clockwork supports **Outage Fault Attribution**. There are two layers — do not conflate them:

- **This incident** (`POST /monitoring/sites/{site}/classify-outage`): tags the latest `TYPE_DOWN` event (`is_sla_exempt` / reason / notes). That is what `UptimeStatsCalculator` uses to exclude downtime from rolling percentages. If the outage is excused, alerts are silenced (`uptime_ignored_at`) for *this* down stretch. **Marking Not Our Fault does not set `sites.uptime_sla_exempt`.** The next outage starts as a legit down unless you also set standing policy. **Mark Legit** clears the event exemption, clears ignore, and also clears standing site SLA flags (overrides a settings-level exemption for this recovery path).
- **Standing policy** (per-site Settings → ignore + SLA exempt): sets `sites.uptime_sla_exempt` / `uptime_exemption_reason`. New down events inherit that via `UptimeStateUpdater::recordEvent()`. Use this when the site is known to stay out of our control (expired domain, paused project).

KPIs and the amber **NOT OUR FAULT** badge treat a site as excused when it is currently down **and** either the standing site flag is on **or** the latest down event is SLA-exempt. So a monitoring-page classify still shows the badge immediately without poisoning the next outage.

- **Legit Outage**: Internal / infrastructure issues (server crash, PHP-FPM error, origin down). Counts toward downtime and reduces 24h, 7d, and 30d uptime percentages.
- **Not Our Fault (SLA Exempt)**: External issues outside agency control (Client DNS change, domain expired, upstream third-party outage, client-requested hold).
  - **Mathematical exclusion**: `UptimeStatsCalculator` excludes excused intervals from `$downtimeSec`. The site's rolling uptime rating is protected (recalculating to 100% or preserving legitimate uptime).
  - **Fleet SLA protection**: Fleet 7d and 30d averages exclude excused outages.
  - **Active outage protection**: Marking an ongoing outage as "Not Our Fault" retroactively excuses the current interval immediately.
  - **Status board representation**: On `/monitoring`, excused sites render with an amber `NOT OUR FAULT` badge with a tooltip showing the cause (e.g. *Client DNS change*) and an SLA protection shield icon `🛡️`, avoiding alarming false-positive red states when infrastructure is healthy.
  - **1-click classification**: From `/monitoring`, operators can click **"Not our fault?"** to immediately classify the *current* outage via modal, or **"Mark Legit"** to revert. That tags the down event only; standing SLA policy lives on the site Settings tab.
  - **Site settings controls**: From `/sites/{site}?tab=settings`, operators can silence alerts and choose whether the silence is for a Legit Outage or an SLA-exempt Not Our Fault *policy* that future downs inherit.

## The 401 / 403 auth-protected carve-out

Sites behind `.htaccess` basic auth, staging gates, or a WAF challenge return 401/403 to anonymous probes. The origin is alive — it's just refusing us. These are classified as **up** (`authProtected`) rather than down:

- **401 with a `WWW-Authenticate` header** (per RFC 7235) → `authProtected = true`, probe succeeds.
- **403 with a WAF / CDN / security-plugin signature** (headers or body from Cloudflare, Sucuri, Imperva/Incapsula, Akamai, CloudFront, Wordfence, ModSecurity and similar) → `authProtected = true`, probe succeeds.
- **Any other 403** → **probe blocked** (see the next section), not up. A plain web-server 403 is also exactly what an emptied or unreadable docroot returns, so calling it "up" hid real breakage. It never pages and never counts as downtime; ops get the probe-blocked notice after the probe-blocked hours. `CLOCKWORK_UPTIME_PLAIN_403_IS_BLOCKED=false` restores the old behaviour (every 403 is up).
- **Bare 401 without `WWW-Authenticate`** → still treated as down — this indicates a malformed backend rather than a real auth gate.

The per-site Overview status pill shows **"Up · auth required"** with a lock icon when the latest state was auth-protected.

If you want to exempt our probe from a CF WAF rule (or from a plain 403 rule on the origin), the default User-Agent is `ClockworkControl/1.0` (overrideable via `CLOCKWORK_UPTIME_USER_AGENT`) plus `(+CLOCKWORK_OPERATOR_CONTACT_EMAIL)` if that's set (see `reference/env-vars`) — `UptimeProber::userAgent()` builds it dynamically. Allowlist whatever your instance's actual User-Agent string is in the WAF and the probe will receive a 200 instead.

## The 429 / plain-403 / WAF-500 carve-out ("probe blocked")

Everything below applies to a plain web-server 403, an explicit appliance WAF block page returning HTTP 500 (such as FortiWeb's `The URL you requested has been blocked` / `Web Page Blocked!`), and a 429 (the chat notice names which status it saw). Some hosts and security plugins rate-limit or challenge automated clients and answer the probe with **HTTP 429 Too Many Requests** while real visitors load the site fine. Counting that as down turned a host's anti-bot rule into a multi-day "outage" in uptime numbers and client reports, so a 429 is now its own result:

- `UptimeProber` returns `UptimeProbeResult::blocked()` (`isProbeBlocked = true`, `succeeded = false`, `Retry-After` kept when sent).
- `UptimeStateUpdater` moves an `up` (or `unknown`) site to the **`probe_blocked`** state once it has answered 429 as many times **in a row** as it takes failures to go down (`monitoring.uptime_failure_threshold`, default 2; counted in `sites.uptime_consecutive_blocked`). Any other answer resets the run, so a single rate-limit blip leaves no event, no action log (nothing reaches the client's wp-admin activity log) and no month-end report hold. Entering the state records a `probe_blocked` row in `site_uptime_events` dated at the run's **first** 429. A 429 does **not** add to `uptime_consecutive_failures`, does **not** set `uptime_last_up_at`, and never transitions the site to `down`. Blocked time never counts as downtime.
- A site that is `down` (or in `maintenance`) and answers 429 **stays** `down` (or in maintenance): a 429 during a real outage is often the overloaded origin's rate limiter. A failure after it belongs to the same outage (no new down event, alert, SMS or diagnosis), and a success is the outage's normal recovery, with the usual "back up" chat, SMS and client messages. Only when the site has answered nothing but 429 for the probe-blocked notice hours (below, default 6) does it move to `probe_blocked`: the outage is closed at the first 429 (and the failure streak reset), so a site that only rate-limits the probe after an outage doesn't show days of downtime, but recovery is not confirmed, so no "back up" alert goes out.
- `sites.uptime_probe_blocked_since` marks the start of the run of 429s, and of the blocked stretch. A single failed probe while blocked does not end it; a success, maintenance, or a real down transition does. A real outage while blocked still goes `down` after the usual failure threshold.
- If a site keeps blocking for **6 hours** (Monitoring → Settings, "Notify when a site blocks the probe for"), one `uptime_probe_blocked` chat notice (naming 429 or 403) goes to the ops channels (Mattermost / Slack, toggleable per channel like every other event). It respects the per-site rules: ignored sites stay silent and inactive sites are skipped. One notice per blocked stretch (`sites.uptime_probe_blocked_alerted_at`); it never pages on-call SMS or client contacts.
- On `/monitoring` the site shows a yellow **BLOCKED** pill and a "probe blocked" filter; the per-site widget shows **Probe blocked**.

The fix is usually on the host: allowlist the `ClockworkControl/1.0` User-Agent (or whatever `CLOCKWORK_UPTIME_USER_AGENT` is set to, plus the Control server's IP) in the host's rate limiter or WAF settings. If real visitors are throttled too, treat it as an outage.

## The 503 maintenance mode carve-out

WordPress core automatic updates (`.maintenance`), popular maintenance plugins (SeedProd, Kadence, WP Maintenance Mode), and hosting panel maintenance modes legitimately return **HTTP 503 Service Unavailable** for SEO protection (RFC 7231 §6.6.4).

Clockwork distinguishes between real server outages and scheduled maintenance. A 503 counts as **maintenance** only on evidence that the site itself is serving a maintenance page:
- the page is the site's own maintenance response: WordPress core's `Briefly unavailable for scheduled maintenance` text, the Companion maintenance screen, a maintenance plugin's markup (e.g. `wp-maintenance-mode`, SeedProd), or a `<title>` naming maintenance (`UptimeProber::MAINTENANCE_SIGNATURES`); **or**
- Control's own last successful maintenance-mode toggle for the site switched it on (the Site Maintenance module's switch on the site page, `POST /sites/{site}/maintenance-mode`, admin-only; `GET` on the same URL reads the current state).

Everything else is **down**, including a 503 with only a `Retry-After` header, or with the words "maintenance mode" somewhere in a proxy's error body. A proxy or load balancer sends `Retry-After` with a plain 503 too, and calling that maintenance hid real outages (no alert, no page). (The SSH auto-diagnosis below still spots a SpinupWP `maintenance.conf` and says so in the down alert.)

When a site is in maintenance mode:
- Status pill shows 🔧 **"Maintenance"** (or `MAINT` on the status board).
- Time in scheduled maintenance does **not** degrade rolling 24h / 7d / 30d uptime percentages.
- Critical outage notifications and on-call SMS pages are suppressed; an informational chat notice is posted instead.
- If the maintenance stretch started straight out of an alerted outage (down → maintenance → up), leaving maintenance also sends on-call the SMS **recovery**, with the downtime since the outage began, so whoever was paged hears it's over.
- **Safety net**: If a site remains in maintenance mode for longer than 2 hours, `IssueCounter` flags it as a lingering maintenance issue to prevent forgotten maintenance windows.

## Per-site opt-out

`sites.uptime_monitoring_enabled` is the flag. Default is true for every site. Toggle from the per-site **Settings** tab when you have a site that legitimately shouldn't be monitored — staging, archived, customer-managed.

Staging-pattern domains (`staging.*`, `dev.*`, `*.staging.*`, `*-dev.*`) get auto-disabled on first import. Manual toggle for everything else.

## Domain ignore list (fleet-wide staging suppression)

The per-site toggle doesn't scale when a whole staging TLD keeps re-appearing — every fresh Pressable clone lands as `something.mystagingwebsite.com` and starts getting probed (and alerting) until someone flips it off. The **Ignored domains** list on `/monitoring/settings` fixes that class of problem once:

- One pattern per line; `*` matches anything, so `*.mystagingwebsite.com` covers every staging clone, present and future. Exact hostnames (no wildcard) work too. Patterns are validated on save — hostname characters plus `*` only, at least one dot (a bare `*` is rejected, since it would silently ignore the entire fleet).
- Matching sites are excluded at the query level (`Site::notDomainIgnored()`, backed by `App\Support\Monitoring\DomainIgnoreList` reading `monitoring.ignored_domain_patterns` from Settings): the probe runner skips them entirely — no checks, no alerts, no state churn — and they disappear from the `/monitoring` board and the Issues down list.
- A `*.example.com` pattern covers subdomains only, **not** the bare apex `example.com` — add a second line if you want both.
- The settings page shows exactly which sites the list currently matches, so you can see a pattern's blast radius right after saving it.
- Scope is uptime monitoring only. Ignored sites stay fully managed everywhere else — updates, security scans, backups, capacity — unlike the server-level ignore flag.

Takes effect on the next probe; no scheduler restart needed.

## Ignoring alerts (when a site is down indefinitely)

Different from disabling. **Ignore** keeps the probe running, keeps the state column updating, keeps the event log honest — it just suppresses the noise. No Mattermost alert, no Issues entry, no nav badge contribution.

Use it when a client's site is offline for a known reason and there's no ETA — domain expired, project paused, hosting moved away — and you don't want it cluttering your daily Issues list. The site still shows on `/monitoring` (with a muted yellow "ignored" badge so you can see the state at a glance), and when it eventually recovers, the event log will show that too — you just won't get pinged.

How: per-site **Settings** tab → "Ignore uptime alerts" section. There's a reason field — fill it in (e.g. "client offline, no ETA"). To stop ignoring, hit **Stop ignoring** on the same screen. Action log entries are written for both directions so there's a record of who paused what and when.

## Tuning the global settings

`/monitoring/settings` exposes four knobs. Change them carefully — they affect every site.

- **Probe interval** — how often we hit each site. Default 5 minutes. The minimum is 1 minute (gives ManageWP-tier sensitivity), max is 15 minutes (gentlest, lowest log noise). Changes only apply on the next `schedule:work` restart.
- **Failure threshold** — how many failures in a row trigger the down transition. Default 2. Lower values = more sensitive (1 = alert on first miss, you'll get noise). Higher values = fewer alerts (6 = ~30 minutes at default cadence before you hear about it). Threshold changes apply on the next probe — no restart needed.
- **Ignored domains** — wildcard patterns that remove matching sites from uptime monitoring entirely (see the section above). Applies on the next probe — no restart needed.
- **Probe-blocked notice** — hours a site may keep answering HTTP 429 before the one-off ops chat notice (1–168, default 6), and before a `down` or `maintenance` site that answers only 429 moves to `probe_blocked`. Applies on the next probe.

## Alert channels & dispatch

Every transition fires through `App\Services\Chat\ChatNotifier` and the notification routing pipeline. Different audiences receive different tiers of notification:

### 1. Operations chat channels (Mattermost & Slack)
- **Mattermost** (`MattermostNotifier`) — ops channel, on by default. 🔴 **Down**: site name, HTTP code or transport error, server, the **auto-diagnosis** (see below) when available, links to the site and its Clockwork detail page. 🟢 **Recovered**: site name, downtime duration, server, link. Channel is set in `.env`: `CLOCKWORK_MATTERMOST_CHANNEL`. Lowercase channel slug — uppercase names are silently rejected by Mattermost.
- **Slack** (`SlackNotifier`) — same event set, an ops-facing alternative/addition to Mattermost. See [Integrations → Slack](/docs/integrations/slack).

### 2. Client-facing Slack
- **Client-facing Slack** (`ClientSlackNotifier`) — only for `site_went_down`/`site_went_up` (plus contact-form events), posted to a per-site webhook the client configures themselves in Companion's wp-admin. Silent no-op for every other event type. See [Integrations → Slack](/docs/integrations/slack).

### 3. Internal on-call emergency SMS (Twilio)
- **On-Call Engineering SMS** (`TwilioSmsNotifier`) — fires strictly for care-plan enabled sites (`care_plan_enabled = true`) to team engineers currently on call (filtered by off-windows). Paging message includes site domain, error code, and brief diagnosis. See [Integrations → Twilio](/docs/integrations/twilio).

### 4. Per-site alert subscribers & client notifications (SMS & Email)
In addition to internal engineering paging, care-plan sites can have specific **Alert Subscribers** attached (`site_notification_subscribers` pivot). These contacts receive client-friendly, reassuring notifications with zero operational jargon or server internals:

- **Client Channels**:
  - **SMS** (`notify_sms`): Delivered instantly via Twilio to the contact's phone.
    - *Down*: `"{Name}, the website {domain} is currently unreachable. Our team has been notified and is investigating."`
    - *Up*: `"{Name}, the website {domain} is back online and responding normally."`
  - **Email** (`notify_email`): Transactional HTML & plain text email sent via Laravel Mail (`SiteDownClientMail` / `SiteUpClientMail`). Contains a clean status indicator, downtime details, and reassurance that the engineering team is handling the incident.
- **Subscriber Management**:
  - Manage all contacts and site assignments centrally at `/settings/notifications` under **Client Alert Contacts**.
  - Or manage subscribers for any specific site directly from its Settings tab (`/sites/{site}?tab=settings` → Card 6 **Alert Subscribers**). You can toggle existing client contacts on/off for that site, or quickly add a new client contact on the fly.
- **Safety**: Client contacts never participate in the internal on-call rotation or off-windows. They only receive notifications for the exact sites they are subscribed to, and only when those sites are on an active care plan.

## Down-event auto-diagnosis

When a site transitions `up → down`, `UptimeDiagnostician` opens a single SSH session to the box and gathers the five signals that explain ~all of the 5xx outages we've ever debugged:

| Signal | What it tells you |
|---|---|
| `maintenance.conf` non-empty | **Maintenance mode is active** (SpinupWP-style layout; file holds `return 503;`). Disable maintenance mode or truncate the file to recover. |
| `/run/php/php*-{site_user}.sock` missing | **PHP-FPM pool socket is gone** — the backend isn't running. `sudo systemctl restart phpX.Y-fpm`. |
| `systemctl is-active php*-fpm` = `failed`/`inactive` | **FPM master service is down** — same fix, restart the service. |
| `/proc/loadavg` ÷ cores > 4× | **Origin is overloaded** — workers timing out under load, the box itself needs attention. |
| Tail of `/sites/{domain}/logs/error.log` | Last 10 nginx error-log lines, in case the cause is none of the above. |

One round-trip, ~1–2 seconds, soft-fails to "could not SSH" if the box itself is unreachable (which is itself a useful signal — "we can't even talk to the server"). The result lands in two places:

- **`site_uptime_events.diagnosis`** — JSON column on the down-event row. Inspectable forever in the per-site event history.
- **Mattermost alert body** — the channel post now leads with the diagnosis summary instead of "Failed 2 probes in a row." For example: *"Maintenance mode is active (SpinupWP-style layout) — /etc/nginx/sites-available/{site-slug}/server/maintenance.conf returns 503. Disable maintenance mode or truncate the file."*

The check runs **once per outage**, on the transition only — not on every probe. Steady-state probing is unaffected. Recovery alerts don't carry a diagnosis (nothing to diagnose when a site is up).

This used to be a 30-minute SSH-and-grep session every time a site went down. The Mattermost alert now tells you what's wrong before you've finished reading it.

## What it's not (yet)

- **No multi-region probing.** Everything probes from the operator's own machine. If you need an outside-the-agency-network viewpoint, that's a v2 feature.
- **No per-site cadence override.** All sites use the global interval. If a client wants 1-min checks while everyone else stays at 5, we'd add nullable `uptime_interval_minutes` columns. Defer until someone actually asks.
- **No SLA report PDF.** The data is in `site_uptime_events` — the report-generation feature is a separate plan.

## Common pitfalls

- **CF cached pages can mask origin death.** If Cloudflare serves a cached homepage even when the origin has imploded, our probe sees 200 → records as up. CF cache TTL determines how long the masking lasts.
- **Broken SSL chain = down.** A missing intermediate CA fails the probe with cURL 60 and we mark it down. That's correct — real visitors get the same error. Coordinate with the daily SSL checker if you're confused.
- **First-probe failures don't transition.** A site that's broken on its first-ever probe stays in `unknown` state with `consecutive_failures = 1` until its second probe fails. ~5-min lag from first detection to alert.
- **Restart required after interval changes.** If you change the cadence on `/monitoring/settings` and forget to restart `schedule:work`, you'll keep firing on the old cron. The settings page tells you this; trust the warning.

## Want more detail?

- The state machine is `App\Services\Uptime\UptimeStateUpdater`; the fleet-wide math (uptime % calculation, bulk computation) is `UptimeStatsCalculator`.
- Code: `app/Services/Uptime/`, `app/Console/Commands/CheckSiteUptime.php`, `app/Http/Controllers/MonitoringController.php`.
