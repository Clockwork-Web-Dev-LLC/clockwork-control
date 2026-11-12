---
title: GridPane
section: Integrations
order: 25
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, gridpane, hosting, control-panel, wordpress]
tracks: [modules/GridPane/**, modules/Core/src/Support/IdempotentRetry.php, app/Models/Server.php, app/Console/Commands/ImportGridPane.php, app/Console/Commands/GridPaneTest.php]
---

GridPane is a dedicated WordPress server management panel and fleet source for Clockwork Control. Architecturally, GridPane mirrors SpinupWP and Cloudways: it provisions and manages **real Linux servers** running Nginx/OpenLiteSpeed, Percona MySQL, and Redis, with each server hosting multiple isolated WordPress installations (`Server` hasMany `Site`).

Clockwork Control interacts with GridPane across two complementary layers:
1. **GridPane REST API v1**: Discovers servers, WordPress sites, system users, and backup schedules.
2. **SSH / Companion Transport**: Executes WP-CLI commands and installs the Clockwork Companion plugin via direct SSH access (`root` or system user) with WordPress document roots at `/var/www/{domain}/htdocs`.

> [!TIP]
> **Hardware Telemetry Pairing**
> Because GridPane servers run on cloud VPS infrastructure (such as DigitalOcean, Hetzner, Vultr, Linode, or Azure), pairing your GridPane integration with the corresponding Cloud VPS provider in Clockwork Control unlocks 5-minute CPU, RAM, disk, and droplet health telemetry directly on your server dashboard.

---

## Configuration & Credentials

You can supply your GridPane API token either via environment variables or through the web UI under **Settings → Integrations**.

### 1. Environment Variables (`.env`)

Add your API token (generated from your GridPane Account Settings → API Keys):

```env
GRIDPANE_API_KEY=your_api_token_here
# Optional (defaults to https://my.gridpane.com/oauth/api/v1). Must be https:// and
# resolve to a public address, or every request is refused (see below):
GRIDPANE_BASE_URL=https://my.gridpane.com/oauth/api/v1
# Safe-by-default: Set to true to prohibit any remote mutations (WP-CLI, SSH writes, Companion installs):
GRIDPANE_VIEW_ONLY=true
```

### 2. Database Integration Credentials

In Clockwork Control's web interface, navigate to **Settings → Integrations** and locate the **GridPane** integration card under *Server Management Panels*. Enter your API Token, toggle View-Only Mode if desired, and click **Save Changes**. (Saving integration credentials is admin-only.)

### Base URL guard

The base URL is an editable credential and every request carries your API key, so `GridPaneClient` refuses to send anything unless the base URL starts with `https://` and passes the SSRF guard (no loopback, private or link-local addresses). A typo like `http://…` or an internal hostname fails loudly with a `RuntimeException` instead of leaking the key in clear text or pointing it at Control's own network.

---

## View-Only (Read-Only) Mode

When using an API key provided by a third-party partner, client, or agency where you only have permission to monitor or audit their fleet, Clockwork Control provides a hardened **View-Only Mode**:

- **Default Setting**: `GRIDPANE_VIEW_ONLY=true` (safe-by-default).
- **Zero API Mutations**: Any call to `POST`, `PUT`, `DELETE`, or remote WP-CLI invocation (`/site/run-wp-cli`) is immediately intercepted and throws a `GridPaneReadOnlyException` before touching the network.
- **Zero Remote File Writes**: Direct SSH command execution (`commandRunner()`) and Clockwork Companion plugin installation (`companionInstaller()`) return `null`, preventing any remote modifications or file deployments.
- **Capabilities Automatically Gated**: `CAP_SSH` and `CAP_COMPANION` report `false` to the application, while read-only inventory syncing (`CAP_SERVER_LINKAGE`), certificate tracking (`CAP_CERT_SYNC`), and orphan detection (`CAP_ORPHAN_DETECTION`) continue operating normally.
- **Visual Feedback**: The diagnostic runner at `/settings/diagnostics` and CLI commands explicitly report `Mode: View Only`.

To grant full management permissions (such as automated plugin updates or companion installations), explicitly set:
```env
GRIDPANE_VIEW_ONLY=false
```

---

## Verification & Diagnostic Probes

To verify that your GridPane API token is valid and able to reach the API:

```bash
php artisan clockwork:test-gridpane
```

This command calls `GET /user`, `GET /server`, and `GET /site`, displaying your account email, total visible servers, and sites.

Additionally, the automated health checker at `/settings/diagnostics` includes the `GridPaneCheck` probe, continuously reporting token validity and round-trip latency.

---

## Inventory Import

To discover and synchronize your GridPane fleet into Clockwork Control:

```bash
php artisan clockwork:import-gridpane
# Or simulate the import without database writes:
php artisan clockwork:import-gridpane --dry-run
```

It also runs on its own every day at **03:40 UTC** (app timezone; `withoutOverlapping`, `onOneServer`) while the GridPane module is enabled.

### How the Import Works:
1. **Server Discovery**: Fetches all servers from `GET /server`. GridPane's server id lives in its own column, `servers.gridpane_server_id` — not in `provider_id`, which stays free for the real cloud instance id that `clockwork:reconcile-provider` fills in. (Older rows that stored the GridPane id in `provider_id` were migrated over and their `provider_id` cleared, so they are no longer polled as if they were cloud instances.)
   - A row already linked by `gridpane_server_id` gets its name and IP refreshed.
   - Otherwise, an existing server with the same IP (added by hand, or imported from another panel or cloud) is **adopted by linking only the GridPane id** — its SSH user, port and cloud provider link are left exactly as they were.
   - Otherwise a new server is created with `provider = 'gridpane'`, SSH user `root` and port `22`.
   - A GridPane server with no valid IP yet (still provisioning, malformed row) is **skipped** until a later run — the import no longer invents a `127.0.0.1` placeholder that would point SSH at the Control host.
2. **Site Discovery**: Fetches all WordPress applications from `GET /site` and system users from `GET /system-user`, and maps each site to its parent server with `hosting_provider = 'gridpane'`, `gridpane_site_id` and the system user.
   - Sites already tracked by **another host** (a SpinupWP, Pressable or custom site with the same domain) are skipped, not re-homed.
   - Sites you have **ingest-excluded** are skipped and stay gone.
   - `wp_path` (`/var/www/{domain}/htdocs`), certificate source and the "is WordPress" flag are only set when a site is created or adopted — later runs don't overwrite your edits.
3. **GridPane detection**: `Server::isGridPane()` is true for any server with a `gridpane_server_id`, whatever cloud provider it runs on — so a GridPane box that `reconcile-provider` later links to its DigitalOcean or Vultr instance still gets GridPane behaviour (and still shows its cloud metrics).
4. **Idempotency**: Re-running is safe; the command prints counts for created / updated / unchanged / linked / skipped rows. If GridPane stops answering partway through pagination, the command warns that the list may be incomplete.

---

## Endpoints Called

All API calls target base URL `https://my.gridpane.com/oauth/api/v1` using HTTP Bearer authentication (`Authorization: Bearer <api_key>`).

Retries follow the shared provider rule (`Modules\Core\Support\IdempotentRetry`): a 429 is retried for any method, a 5xx or dropped connection is retried only for `GET`/`HEAD`, and other 4xx answers are never retried. A write such as the WP-CLI dispatch below is never sent twice just because the first response got lost.

| Method | Endpoint | Purpose in Clockwork Control |
|---|---|---|
| `GET` | `/user` | Validates API token and retrieves account profile for diagnostic checks. |
| `GET` | `/server` | Discovers all managed VPS servers for inventory import and status polling. |
| `GET` | `/server/{id}` | Fetches individual server details, IP addresses, and provisioned services. |
| `GET` | `/site` | Discovers all WordPress sites, domains, and assigned system users. |
| `GET` | `/site/{id}` | Retrieves specific site configurations and document roots. |
| `GET` | `/system-user` | Inspects system users configured on servers. |
| `GET` | `/backups/schedules/site/{id}` | Inspects automated local and remote backup schedules. |
| `PUT` | `/site/run-wp-cli/{id}` | Dispatches remote WP-CLI commands through GridPane's API when SSH is disabled. |

---

## Capabilities & Transport

GridPane implements `Modules\Core\Contracts\HostingProvider` with the following capability flags:

- `CAP_SSH`: **Supported** in Full Access mode; disabled (`false`) when View-Only mode is active.
- `CAP_SERVER_LINKAGE`: **Supported**. Sites link directly to physical/virtual `servers` records.
- `CAP_CERT_SYNC`: **Supported**. External SSL certificate states are tracked and monitored.
- `CAP_ORPHAN_DETECTION`: **Supported**. Alerts if a site's parent server or panel record is removed.
- `CAP_COMPANION`: **Supported** in Full Access mode; disabled (`false`) when View-Only mode is active.
- `CAP_PERFORMANCE_SCAN`: **Delegated**. PageSpeed / Lighthouse scans run through standard web engines.
