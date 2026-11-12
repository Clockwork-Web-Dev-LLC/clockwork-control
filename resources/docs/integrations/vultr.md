---
title: Vultr
section: Integrations
order: 13
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, vultr, monitoring]
tracks: [modules/Core/src/Contracts/ReportsInstanceStates.php, modules/Vultr/src/**, app/Console/Commands/PollServers.php, app/Console/Commands/ReconcileProvider.php]
---

The fourth cloud provider Clockwork polls, alongside [DigitalOcean](/docs/integrations/digitalocean), [Hetzner](/docs/integrations/hetzner), and [Azure](/docs/integrations/azure). Same role: read-only, monitoring-only, never used for power actions. While Vultr's public API has no metrics time-series endpoint, servers on Vultr receive automated CPU, load, and RAM spike monitoring via the [AiRemedy](/docs/features/ai-remedy) SSH watchdog (`clockwork:watch-server-spikes`).

Status: **verified in production** (the module manifest's status) — instance discovery, hardware-spec reconciliation, IP matching and suspended-instance detection all run against real Vultr servers.

## Why we use it

Some servers in the fleet live on Vultr rather than DigitalOcean. Clockwork detects which is which from SpinupWP's `provider_name` field on each server payload (`DigitalOcean`, `Hetzner`, `Linode`, `Vultr`, `Custom`) and stores the lowercased value on `servers.provider`, or via `clockwork:reconcile-provider` matching a manually-added server's hostname/IP against the account's live instance list.

## What's different from DigitalOcean

Vultr's REST API v2 has no equivalent of DO's `/monitoring/metrics/droplet/*` series — no CPU, memory, disk, or load time-series API. To monitor Vultr instances, `VultrCloudProvider::metrics()` uses a fast single-shot SSH probe (`vmstat`, `free`, `df`, `/proc/loadavg`) to collect real-time CPU %, memory %, disk %, and 1-minute load average. If SSH credentials are not configured or the connection fails, it gracefully falls back to null values.

Plan-slug naming is also its own scheme: `vc2-*` (Cloud Compute), `vhf-*` (High Frequency), `vhp-*` (High Performance), `voc-*` (Optimized Cloud / Dedicated vCPU), `vdc-*` (Dedicated Cloud), `vbm-*` (Bare Metal). `Modules\Vultr\VultrCloudProvider::sizeTier()` maps these to the human tier label shown in the server header; an unrecognized prefix falls back to the raw slug, same convention as every other `CloudProvider` adapter.

There's also no dedicated Font Awesome brand icon for Vultr — `iconClass()` reuses the generic `fa-solid fa-server` mark with Vultr's brand blue (`#007BFC`) as the accent color instead.

## Setup

1. Create a read-only API key at `my.vultr.com/settings/#settingsapi`.
2. Set `CLOCKWORK_VULTR_API_KEY` in `.env` (or `/settings/integrations`).
3. Test at `/settings/diagnostics` — the Vultr check hits `GET /account` and reports the authenticated account's name/email.

There's no dedicated `clockwork:vultr-test` artisan command (unlike DO/Hetzner/Azure, which predate the diagnostics-check pattern) — the `/settings/diagnostics` page is the only connectivity check. (WP Engine, Kinsta and Cloudways do have test commands: `clockwork:wpengine-test`, `clockwork:kinsta-test`, `clockwork:cloudways-test`.)

## Auth

Bearer token in the `Authorization` header. `Modules\Vultr\VultrClient` reads it via `CredentialResolver` (`vultr.api_key` — database first, `config('clockwork.vultr.api_key')`/`.env` fallback).

## Endpoints we call

Base URL `https://api.vultr.com/v2` (override via `CLOCKWORK_VULTR_BASE_URL`).

| Method | Path | Purpose |
|---|---|---|
| GET | `/account` | Auth probe — `/settings/diagnostics` Vultr check. |
| GET | `/instances` | List every instance on the account, cursor-paginated (`meta.links.next`, not offset-based like DO/Hetzner). Used for IP↔server matching during `clockwork:reconcile-provider` and for the alive/dead check in `clockwork:poll-servers`. |

No metrics endpoint exists to call — see "What's different from DigitalOcean" above.

## Files

- `modules/Vultr/src/VultrClient.php` — the HTTP client. Cursor-paginates `/instances` internally so callers always get the full list in one call.
- `modules/Vultr/src/VultrCloudProvider.php` — the `CloudProvider` adapter (size tier, always-null metrics, alive-id/IP matching).
- `modules/Vultr/src/VultrCheck.php` — the `/settings/diagnostics` connectivity probe.
- `modules/Vultr/src/VultrServiceProvider.php` — registers the client binding, `CloudProvider`, and diagnostics check with the module registry.
- `app/Console/Commands/PollServers.php` / `ReconcileProvider.php` — dispatch to `VultrCloudProvider` for `provider='vultr'` rows via `CloudProviderRegistry`.
- Config: `config/clockwork.php` → `vultr` key.

## Scheduled jobs that depend on it

| Cadence | Command |
|---|---|
| every 5 min | `clockwork:poll-servers` — checks alive/dead state for Vultr servers; contributes no CPU metric. |
| daily 03:45 UTC | `clockwork:reconcile-provider` — fills in `provider_id`/`size_slug`/`vcpus`/`memory_mb`/`disk_gb` for Vultr servers the import couldn't link. `clockwork:import-spinupwp` (hourly at :30) now cross-references Vultr by IP too when `CLOCKWORK_VULTR_API_KEY` is set, and only writes provider fields when that cross-reference actually matched — it never wipes a link reconcile-provider made. Anything still unlinked (manual adds, servers SpinupWP didn't know about yet) gets matched against the live `/instances` list by IP here. |

## Off, suspended or locked instances

`clockwork:poll-servers` also reads each instance's state from the provider listing (`status: suspended` → suspended; `server_status: locked` → locked; `power_status: stopped` → off). When an instance is **off**, **suspended** or **locked**, the server is set to `unknown`, metrics polling is skipped, the state is recorded in `servers.provider_state`, and one chat alert goes out per change of state (suspensions add a "check the billing on the provider account" hint). The server also shows up on `/issues` under **Instance Not Running** (emergency priority by default). When the instance is running again the column is cleared and a recovery message is sent. Transitional states (booting, resizing) change nothing.

Before this, a suspended or powered-off instance still counted as alive: its metrics just failed and it quietly went `unknown` with no alert. An empty instance listing from an HTTP 200 is treated as "can't judge this run", not as every server deleted.

## Why we don't use the Vultr API for power actions

Same reason as every other cloud provider here. Vultr's `POST /instances/{id}/reboot` is a hard reset — risks InnoDB corruption on a live MySQL instance. We use `sudo shutdown -r +1` over SSH so the OS flushes filesystems cleanly first.

## Gotchas

- **No cloud time-series API.** Vultr's public REST API has no metrics time-series endpoint. Metrics are collected via SSH probe (`vmstat`, `free`, `df`, `/proc/loadavg`), which requires valid SSH credentials on the server.
- **Cursor pagination, not page-number.** `VultrClient::instances()` follows `meta.links.next` until it comes back empty — different shape from DO's `links.pages.next` URL and Hetzner's `meta.pagination.next_page` integer. Don't copy-paste pagination logic between these three clients without checking the actual response shape.
- **Server match is best-effort by public IPv4** (`main_ip`, plus any `v4[].ip` marked `main_ip`). Same limitation as DO/Hetzner — a Vultr instance with only a private network won't auto-link.
