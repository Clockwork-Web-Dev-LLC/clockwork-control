---
title: Review queue
section: Features
order: 20
updated: 2026-11-12
author: Aaron Reimann
tags: [bans, review-queue, security, fail2ban, pressable]
tracks: [app/Http/Controllers/{BansController,ReviewQueueController,BlockedIpsController,SitesController}.php, app/Console/Commands/{AutoApproveRepeats,ProcessPendingBans,PruneExpiredBans}.php, app/Models/BlockedIp.php, app/Models/ReviewQueueEntry.php, app/Services/Fail2ban/SiteReportedIpFilter.php, app/Services/Fail2ban/IgnoreIpListBuilder.php, app/Services/Fail2ban/BanRetention.php, app/Support/BanHistoryRow.php, database/migrations/2026_09_14_210000_backfill_review_queue_and_blocked_ips_server_id.php, resources/views/dashboard/bans/**, resources/views/settings/index.blade.php]
---

Suspicious IPs reported by sites (Gatekeeper / legacy LLAR lockouts and Wordfence blocks) land in the review queue at `/bans/queue`. You scan, click Approve or Dismiss, and approved IPs go to fail2ban via SSH (or get auto-banned straight away if the server has `auto_ban_llar` enabled). Auto-approve-repeats can short-circuit the human step for IPs with 2+ distinct lockouts across the fleet. Exploit Shield bans don't pass through the queue at all — see [Exploit Shield](/docs/features/exploit-shield).

**fail2ban needs SSH to a server we manage.** Host-level blocking (`fail2ban-client` over SSH) needs server access that managed hosts like Pressable don't grant. Pressable sites with Gatekeeper still report their lockouts into the queue over signed Companion REST, for fleet-wide visibility and repeat-offender tracking, while Gatekeeper's own HTTP 429 does the blocking in WordPress.


## The bans page

`/bans` has three tabs:

- **Queue** (`/bans/queue`) — pending entries awaiting decision.
- **Active** (`/bans/active`) — bans still in force: `unbanned_at` is null **and** `expires_at` hasn't passed (`BlockedIp::active()`). Every ban records `expires_at` = ban time + the jail's 24-hour `bantime`, because fail2ban drops the block then whatever we think. The nav badge, the site Bans tab and header count, and the Weird Stats tile all use the same rule, so an expired-but-never-unbanned row no longer inflates the numbers. Expired rows stay in the table for audit until retention archives them.
- **History** (`/bans/history`) — the 50 most recent approve / dismiss / unban / expire events.

The old URLs `/review` and `/blocked-ips` 301-redirect to the new tabs. Mutation endpoints (`/review/{entry}/approve`, `/blocked-ips/{ip}/unban`) keep their old paths because forms in dashboard partials still post to them.

## Per-row actions

On a queue row:

- **Approve** — bans right away over SSH on the entry's server and turns the entry into a `BlockedIp` row.
- **Dismiss** — drop, don't ban. Audit row in `action_logs`.
- **Bulk Approve / Bulk Dismiss** at the top of the page when you want to clear a batch (admin-only). Bulk approve marks entries `queued_for_ban`; the minute worker does the banning.

On an active row:

- **Unban** (admin-only) — `fail2ban-client set clockwork unbanip` over SSH, then mark `unbanned_at` locally. If another active ban still covers the same IP on that server, the firewall entry is left in place (fail2ban holds one ban per IP per server).

The **Active** tab's search box filters instantly as you type, no need to hit Enter — same client-side pattern as [Features → Sites (fleet view)](/docs/features/sites-fleet-view#what-you-see); see that page for how it works and its "current page only" limitation.

## Auto-approve repeats

The toggle at the top of `/bans/queue` (admin-only) enables auto-approval for IPs with **2+ distinct lockout events** across all their pending entries. `clockwork:auto-approve-repeats` runs every minute and promotes any qualifying IP (`decided_by = auto-repeat`). The same site locking an IP out twice (two different unlock times) and two servers locking it out once each both qualify.

What counts is distinct lockouts, not pull sightings: one still-active lockout seen by six pulls in a row is **one** event. (It used to count sightings, so a single mistyped password could get someone banned fleet-wide.) Entries created before event keys were tracked count as one event.

When the toggle is off, the command becomes a no-op without removing the schedule entry. So you can flip it on for a noisy week and back off without restarting anything.

## Ban retention & bulk clearing

Linux fail2ban jails lift the block after 24 hours (`bantime = 86400`), and every ban row records that as `expires_at`. The row then drops off **Active** but keeps `unbanned_at` null until retention archives it. Because the expiry is recorded, an attacker who comes back after their ban lapsed is banned again instead of being skipped as "already banned". Repeat-offender auto-approve keys off pending `review_queue` entries, not these rows.

- **Configurable retention policy** (`bans.retention_months`, default 12 months / 1 year; changing it is admin-only). Adjust from `/bans` via the "Policy" card or `/settings` → Fleet Policies → Firewall & Ban Retention (that card links to `/bans/active`).
- **Nightly automated cleanup** (`clockwork:prune-expired-bans` scheduled at 04:33 daily) sets `unbanned_at` and `decided_by = retention` on rows older than the threshold. The original `llm_verdict` is left intact. Action log type is `ban_expired` with actor `auto`.
- **Bulk Clear tool** (`/bans/active` → "Bulk Clear", admin-only): prune on demand by cutoff (1, 3, 6, 12 months, or all active bans). Same archive shape; action log actor is `manual`. Cutoff values are allow-listed — a negative `months` value is rejected, not treated as "clear everything."

## How an entry gets here

Two sources feed the queue:

- **Gatekeeper / LLAR lockout pull** every 15 min (`clockwork:pull-llar-lockouts`, alias `clockwork:pull-lockouts`). Queries Companion's `GET /wp-json/clockwork/v1/lockouts` over HMAC-signed HTTPS. If REST fails on a site with MySQL creds, it falls back to reading the native `<prefix>clockwork_lockouts` table directly. Gated by `IngestScheduleGate`.
- **Wordfence blocks pull** every 15 min (`clockwork:pull-wordfence-blocks`). Same gate.

nginx tailing (`clockwork:tail-nginx-logs`, every 5 min) feeds `threat_logs` and [Exploit Shield](/docs/features/exploit-shield), not this queue.

### Sites are not trusted input

A site can report anything — an old plugin, a misconfigured proxy, or a compromised site. Before rows are queued, `SiteReportedIpFilter` drops anything that isn't a valid, publicly routable IP (private/reserved addresses are a proxy or load balancer, never the visitor) and accepts at most `CLOCKWORK_BANS_MAX_LOCKOUTS_PER_SITE` rows (default **200**) per site per pull; the overflow is logged (`*.pull.per_site_cap_exceeded`).


## Pre-filter at ingest

Before anything reaches the queue, `App\Services\Fail2ban\IgnoreIpMatcher` filters protected addresses: Cloudflare's v4/v6 edges, loopback, every monitored fleet server (servers recorded by DNS name are resolved, A + AAAA) and Control's own egress IPs from `CLOCKWORK_CONTROL_EGRESS_IPS`. Without that last one, anyone who could trip a site's login limiter from Control's address could get Control banned on every server. These get dropped on the floor and counted as `filtered_protected` in the run summary. This is what stops us from banning Cloudflare on a CF-proxied site whose nginx logs still record CF edges as `REMOTE_ADDR`.

The matcher uses the same protected list that `ignoreip` uses on the server-side fail2ban jail, so the in-app filter and on-server whitelist can never drift.

## What "approved" actually does

Single **Approve** bans synchronously. Bulk approve and auto-approve go through the worker:

1. The entry is set to `queued_for_ban` with `decided_by='manual'` (or `'auto-repeat'`).
2. `clockwork:process-pending-bans` (every minute, up to `--limit=25` per tick) **claims** each entry with a conditional update to `processing` before acting, so two overlapping runs can never both ban it (no duplicate rows or chat posts). A claim older than 10 minutes belongs to a run that died and is taken over.
3. `Fail2banClient` checks `IgnoreIpMatcher` again (defence in depth) and runs `sudo -n fail2ban-client set clockwork banip <ip>` over SSH.
4. A `BlockedIp` row is written with `banned_at` and `expires_at` (unless an active ban for that IP on that server already exists).

If the ban fails — including a refusal because the IP became protected between approve and execute — the entry is marked **failed** with the reason appended; it doesn't go back to pending.

## Chat notification on ban

Every ban — manual (`BlockedIpsController::ban`), single review-queue approval (`ReviewQueueController::banSingle`), the bulk-approve processor (`clockwork:process-pending-bans`), and both auto-ban paths (`clockwork:pull-llar-lockouts` / `clockwork:pull-wordfence-blocks`) — fires `ChatNotifier::ipBlocked($blocked)` right after the `BlockedIp` row is created. The message shows the IP, server, source, LLM verdict (if any), site (if scoped), and `decided_by` (`auto` for the automated paths, the reviewer's name for a manual approval). Toggle it per-channel like any other event — `ip_blocked` in `ChatNotifier::EVENTS`, on by default and intentionally excluded from the `is_inactive` quiet-site gate (an active ban is treated as an incident, not a routine nag).

## Server-side pre-requisites

A server can't ban anything until "Provision fail2ban" has been clicked on its detail page once. Without provisioning, queued bans for that server's sites stay in the queue forever. See [Integrations → SSH + fail2ban](/docs/integrations/ssh-and-fail2ban).

## When the queue stops moving

Two common causes:

- **The scheduler isn't running.** Approved entries sit in `queued_for_ban` forever. See [Runbooks → Scheduler stuck](/docs/runbooks/scheduler-stuck).
- **Ingest is paused.** Check `/settings/ingest` — the per-source toggles control whether new entries arrive.

If you ever ban the wrong IP and need to undo it everywhere, see [Runbooks → Bad IP ban recovery](/docs/runbooks/bad-ip-ban-recovery).
