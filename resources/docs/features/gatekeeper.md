---
title: Gatekeeper (Native Login Protection)
section: Features
order: 22
updated: 2026-11-12
author: Aaron Reimann
tags: [gatekeeper, brute-force, security, login-protection, companion, fail2ban, pressable, modules]
tracks: [modules/Gatekeeper/**, app/Services/Gatekeeper/**, app/Console/Commands/PushGatekeeperSettings.php, app/Console/Commands/GatekeeperRollout.php, app/Console/Commands/PullLlarLockouts.php, app/Console/Commands/DetectLoginProtectionLoss.php, app/Http/Controllers/GatekeeperSettingsController.php, app/Services/Fail2ban/SiteReportedIpFilter.php, resources/views/settings/gatekeeper.blade.php, resources/views/dashboard/site/tab-settings.blade.php]
---

# Gatekeeper (Native Login Protection)

## What it is, and a bit of history

**Gatekeeper** is the login-lockout engine that lives inside **Clockwork Companion** (and Clockwork Renegade). It replaces Limit Login Attempts Reloaded (LLAR): same job — count failed logins per IP, lock the IP out for a while — without LLAR's ads, upsell banners and scary "thousands of attacks!" widgets that kept generating panicked client tickets. It also works on hosts where Control has no SSH or MySQL access (Pressable), because lockouts come back over signed Companion REST instead of a direct DB read.

**Important history:** Gatekeeper first shipped in Companion **1.39.1**, but from a branch that was never merged. Every Companion release after that — **1.40 through 1.43.2** — went out *without* it. Sites that had been moved off LLAR onto Gatekeeper lost login-attempt limiting entirely, and Control skipped them silently because they stopped advertising the `gatekeeper` capability. The next Companion release (after 1.43.2) restores it under the same names 1.39.1 used (`clockwork_gatekeeper_settings` option, `{prefix}clockwork_lockouts` table, hourly `clockwork_gatekeeper_prune` cron). Sites that had it enabled resume enforcing as soon as they upgrade — nothing needs to be pushed from Control.

So: if a site is on Companion 1.40–1.43.2 and was migrated off LLAR, it currently has **no** login limiter. That's exactly what [login-protection-loss detection](#login-protection-loss-detection) now flags.

## Optional, off by default

- The `gatekeeper` module can be switched off at **Settings → Modules**. With it off, the settings page redirects there, the nightly push quietly skips, and loss detection returns nothing.
- Fleet default `enabled` is **false**. Turn it on at `/settings/gatekeeper`, or per site.
- Per site you can inherit the fleet setting, force it on, or force it off (e.g. sites behind enterprise SSO or Cloudflare Access).

## How the engine behaves (Companion side)

- Hooks `authenticate` at priority 5, before WordPress checks the password, so a locked IP gets a 429 (or an XML-RPC fault / JSON 429) without burning CPU on bcrypt.
- Attempts are reserved atomically before the password check and handed back when the credentials turn out valid, so parallel requests can't exceed the threshold. A successful login does **not** clear an address's earlier failures.
- IPv6 addresses are counted per **/64**. Consecutive lockouts are forgotten after `consecutive_reset_seconds` (24h).
- On multisite the lockout table and policy are network-wide (schema v2).
- Only a dispatched `clockwork/v1` REST route is exempt — not any URL that merely mentions it — so Control can't lock itself out and an attacker can't sneak past with a crafted URL.
- Uses the persistent object cache when there is one, the `{prefix}clockwork_lockouts` table otherwise.
- A private/loopback **TCP peer** (a proxy, a health check, the server itself) isn't counted. A private address that arrived in a forwarding header is the client's own claim and *is* counted.

### Which IP is "the client"

`CF-Connecting-IP` / `X-Forwarded-For` are honoured only when the TCP peer is a **trusted proxy**: Gatekeeper's Trusted Proxies setting (edited on the site's **Clockwork → Gatekeeper** page — the one setting Control doesn't push), the `CLOCKWORK_COMPANION_TRUSTED_PROXIES` wp-config constant (comma-separated IPs, CIDRs, or the keywords `cloudflare` and `private`), or the `clockwork_companion_trusted_proxies` filter. With none of those set, the older `CLOCKWORK_COMPANION_TRUST_PROXY = true` now means "trust Cloudflare's ranges and private peers". A site behind a public-IP proxy that isn't Cloudflare must list that proxy, or every visitor shares the proxy's counter.

### Rescue switch

```php
define('CLOCKWORK_GATEKEEPER_DISABLE', true); // in wp-config.php
```

Switches enforcement off on that server without touching the stored policy or deactivating Companion.

## Policy defaults (Control's fleet policy)

| Key | Default | Notes |
| :--- | :--- | :--- |
| `enabled` | `false` | Fleet default; per-site overrides win |
| `threshold` | `4` | Failures before a lockout |
| `window_seconds` | `1200` (20 min) | Window failures accumulate in |
| `lockout_seconds` | `1200` (20 min) | Standard lockout |
| `consecutive_lockouts_for_extended` | `4` | Lockouts before the extended one |
| `extended_lockout_seconds` | `86400` (24 h) | Extended lockout |
| `headline` / `body` | "Too many failed login attempts" / "Please wait {duration} before trying again." | Lockout page copy; `{duration}` and `{ip}` placeholders |
| `support_label` / `support_email` / `support_url` | "IT Helpdesk" / empty / empty | Support contact on the lockout page |
| `show_ip` | `true` | Shows the visitor's IP with a copy button |
| `show_unlock_link` | `true` | Only matters when an unlock URL is set |
| `unlock_url` | **empty** — from `CLOCKWORK_GATEKEEPER_UNLOCK_URL` | See below |

**Unlock URL:** there's no hard-coded default any more. The fleet default comes from `CLOCKWORK_GATEKEEPER_UNLOCK_URL` in `.env`; if that's unset and nobody fills in the field on `/settings/gatekeeper`, lockout pages show **no unlock link**. Set it if you run an unlock console.

**Ignore lists:** every push merges Cloudflare's edge ranges, every fleet server's address and Control's egress IPs (`CLOCKWORK_CONTROL_EGRESS_IPS`) into `ignore_cidrs` / `ignore_ips`, plus your fleet and per-site entries. Custom CIDRs are validated the same way at fleet and site level: an IPv4 prefix of /8–/32 or IPv6 /24–/128; anything broader or malformed is dropped on save.

## Managing it in Control

- **`/settings/gatekeeper`** — fleet policy (saving and **Push to Fleet** are admin-only).
- **Site → Settings tab** — per-site override, thresholds, support copy, ignore lists, **Push to site** (admin-only).
- **`clockwork:push-gatekeeper-settings [--site=]`** — daily at **06:40** (UTC). Rebuilds every payload from fleet default + overrides. Sites whose Companion doesn't advertise `gatekeeper` are **skipped and named** in the output and in the `gatekeeper.push_skipped_missing_capability` log entry — a bare count hid a fleet-wide regression once already.
- **Unlocks:** Companion's `DELETE /wp-json/clockwork/v1/lockouts` clears Gatekeeper and legacy LLAR lockouts together.

## Login-protection-loss detection

`clockwork:detect-login-protection-loss [--dry-run]` runs daily at **06:45** (UTC), after the capability refresh and the 06:40 push.

A site counts as **lost** when Control means it to run Gatekeeper (explicit per-site "on", or fleet default on and Companion installed with no override), it's a monitored WordPress site, Companion is missing or doesn't advertise `gatekeeper`, and there's no other limiter: LLAR and Wordfence flags are off and the latest Companion snapshot shows no other active login-limiter plugin.

- On a transition to lost: stamps `sites.login_protection_lost_at` and fires the chat event **`login_protection_lost`** with the reason (no Companion, or "Companion X doesn't advertise gatekeeper").
- On recovery: clears it and fires **`login_protection_restored`** with why (Gatekeeper back, LLAR/Wordfence/another limiter active, or no longer expected).
- Silent while nothing changes. **The first run after upgrading alerts once for every site already in that state** — on a fleet that ran Companion 1.40–1.43.2, expect a burst.
- The **Issues** page has a **Login Protection Lost** category (default level: pressing) listing the current set.

## Migrating sites off LLAR

`clockwork:gatekeeper-rollout` (`--site`, `--scope=all|no-companion|llar`, `--limit=20`, `--dry-run`, `--force`, `--throttle-ms=2000`, `--skip=`) does, per site, each step gating the next:

1. Install/upgrade Companion if it's missing or too old to advertise `gatekeeper`, then re-read `/health`.
2. If LLAR was active: persist a per-site `enabled: true` override, then push. (The override matters — the 06:40 push rebuilds from fleet default + overrides and would undo a bare push.) Sites that never had LLAR get Companion but Gatekeeper stays at the fleet default.
3. Only if the push succeeded **and** `Site::gatekeeperEnabled()` is true: deactivate LLAR (network-wide first, then single-site) and delete it over Companion REST. `CompanionProtectedPlugins` refuses LLAR removal otherwise.
4. Set `llar_enabled = false` and log `llar_retired`.

**Companion no longer deactivates LLAR on its own.** 1.39.1 switched LLAR off whenever an enabled policy was saved; the restored engine doesn't. Step 3 is the only thing that removes LLAR, and running both meanwhile is harmless.

> The original rollout migrated every targeted site — but onto Companion 1.39.1. Sites that then upgraded to 1.40–1.43.2 lost Gatekeeper again. Re-check them with the loss detector after upgrading Companion.

### What "protected" means

`Site::gatekeeperEnabled()` / the `gatekeeperProtected()` scope: Companion installed, `gatekeeper` capability advertised, and a per-site `enabled: true` override or the fleet default. Weird Stats' coverage matrix, "Unprotected sites", and the WordPress Plugins tiles use it alongside `llar_enabled` and `wordfence_enabled`. Control can't install LLAR any more (removed in 1.10.1); `llar_enabled` survives as a detected-state column.

## fail2ban and the review queue

- `clockwork:pull-llar-lockouts` (alias `clockwork:pull-lockouts`, every 15 minutes inside the ingest window) pulls active Gatekeeper and legacy LLAR lockouts via `GET /wp-json/clockwork/v1/lockouts`.
- Reported IPs are sanitized first (`SiteReportedIpFilter`): private/reserved and malformed addresses are dropped, and at most `CLOCKWORK_BANS_MAX_LOCKOUTS_PER_SITE` (200) rows per site per pull are accepted. Protected addresses (Cloudflare, fleet servers, Control's egress IPs) are never banned.
- On a server with **auto-ban** on, a lockout is banned in the `clockwork` jail right away (`decided_by: llar-auto`); otherwise it goes to the [review queue](/docs/features/review-queue).
- Pressable sites have no jail, so Gatekeeper's own 429 is the defence and lockouts only feed the queue's repeat-offender tracking.

## Known limitations

- **IPv6:** Gatekeeper reports a lockout as its **/64 network address**. Control bans that literal address, which does **not** cover the rest of the /64.
- **Companion + Renegade on one site:** each failed login is counted twice (both engines see it), so the effective threshold is halved.
- Trusted Proxies is site-local; Control doesn't push it.

Related: [Review queue](/docs/features/review-queue), [Exploit Shield](/docs/features/exploit-shield), [Clockwork Renegade](/docs/features/clockwork-renegade).
