---
title: Kinsta
section: Integrations
order: 23
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, kinsta, hosting, wordpress]
tracks: [modules/Kinsta/src/**, modules/Core/src/Support/IdempotentRetry.php, app/Console/Commands/KinstaTest.php]
---

Kinsta is our fourth WordPress hosting provider. Same shape as WP Engine and Pressable — **no server concept at all** — but Kinsta's resource hierarchy is a level deeper: Company → Site → Environment, where a "site" is the logical WordPress project and each "environment" (live, staging, ...) is the thing that actually has files, a database, and SSH access. Clockwork's `sites.kinsta_environment_id` addresses an environment directly. See [Concepts → Server, Site, Care plan, Hosting tier](/docs/concepts/server-site-care-plan) for how the no-server shape reshapes the Server/Site relationship.

> [!TIP]
> **Looking for Testers!**
> Have a live Kinsta account? You can help test this integration! Follow our [Contributing & Module Testing Guide](/docs/getting-started/contributing) to plug in credentials, verify endpoints, vibe code any fixes with Claude, and open a PR back.

## Honesty about what's confirmed here

**This module has not been exercised against a live Kinsta account.** Auth (a single static Bearer API key, no OAuth dance) and the `ssh/set-status` / `ssh/generate-password` / `ssh/set-allowed-ips` endpoint paths were confirmed to exist during this module's research, but one piece is a genuine, explicitly-flagged guess:

- **`sshConnectionInfo()` — the biggest unverified assumption in this module.** Kinsta's API clearly has *some* notion of per-environment SSH state (the three endpoints above prove that), but no endpoint that returns the connection **host/port/username** was confirmed live. This method guesses that `GET /sites/environments/{id}` carries SSH connection details nested under one of `ssh_connection`/`ssh`/`sftp`, with `host`/`hostname`, `username`/`user`, and `port` fields inside. If that guess is wrong, `KinstaSshCommandRunner` and `KinstaCompanionInstaller` fail cleanly with a `RuntimeException` — neither has a hardcoded fallback host that could mask the gap silently.
- The WP root is assumed to be `public` relative to the SSH landing directory — also unconfirmed.

Confirm both against a real environment before relying on SSH-based features (command execution, Companion install) in production.

## Setup

1. Create an API key in the MyKinsta dashboard under Company Settings → API Keys.
2. Set in `.env`:

   ```env
   CLOCKWORK_KINSTA_API_KEY=...
   # Safe-by-default: Set to false only when you are ready to enable writes and Companion deployment
   CLOCKWORK_KINSTA_VIEW_ONLY=true
   CLOCKWORK_KINSTA_SSH_PASSWORD=...   # optional — see below
   ```

3. Test:

```bash
php artisan clockwork:kinsta-test
# Or using the standardized alias:
php artisan clockwork:test-kinsta
```

Displays operating mode (`Full Access` or `View Only`) and reports API token validation status.

## View-Only (Read-Only) Mode

Kinsta defaults to **View-Only Mode** (`CLOCKWORK_KINSTA_VIEW_ONLY=true`) to safeguard unverified accounts and client-owned environments:

- **Zero API Mutations**: Any call to `POST`, `PUT`, or `DELETE` throws a `KinstaReadOnlyException` before sending HTTP requests (including SSH status toggles, password generation, or backup restores).
- **Zero Remote Writes**: `commandRunner()` and `companionInstaller()` return `null`, preventing SSH command execution and Clockwork Companion plugin deployment.
- **Gated Capabilities**: `CAP_COMPANION` reports `false`. Read-only site and environment discovery operates normally.
- **Diagnostic Reporting**: Diagnostics at `/settings/diagnostics` append `· Mode: View Only`.

To enable write actions and Companion deployment on verified accounts, set:
```env
CLOCKWORK_KINSTA_VIEW_ONLY=false
```

### SSH password: bring your own, or let it be generated on demand

Kinsta doesn't do key-based SSH — access is by password, toggled and rotated through the API. Kinsta's `generate-password` call **replaces** the environment's SSH/SFTP password, so it has to be used sparingly:

- If `CLOCKWORK_KINSTA_SSH_PASSWORD` is set, that password is used for every environment and Control never generates one. Use this if you'd rather manage SSH-enablement and the password yourself.
- If it's unset, `KinstaSshPasswordStore` turns SSH on and generates a password the **first** time an environment is used, then keeps it (encrypted, in `app_settings`, one per environment; generation happens under a lock so two jobs can't both rotate it). Later commands and installs reuse the kept password.
- If the environment stops accepting the kept password (someone reset it in MyKinsta), Control forgets it and generates a fresh one once, then retries.

Older builds called `generate-password` on every single command, which broke anyone else's saved SFTP credentials for that environment. That no longer happens.

## Auth

- **REST API**: static Bearer token (`CLOCKWORK_KINSTA_API_KEY`) — no expiry to manage, unlike Pressable's OAuth2 `client_credentials` flow.
- **SSH**: password-based via `Modules\Core\Support\SshConnector` — the same generic, `Server`-independent SSH primitive WP Engine's module uses (built because Kinsta/WP Engine sites have no `Server` row for `App\Services\Ssh\SshClient` to hang off of).

## How the key check reads Kinsta's answers

Kinsta's site-listing endpoint requires a `company` query param this module doesn't collect as a credential, so a *valid* key still comes back 400/422 against a bare `GET /sites`. `KinstaClient::ping()` (and `KinstaCheck`, which calls it) reads the status like this:

- **2xx, or 400/422** — the key was accepted. Pass.
- **401 or 403** — the key was rejected. Fail.
- **429, any 5xx, or any other non-2xx** — Kinsta didn't confirm the key either way. Fail with "try again later".

Earlier builds treated *anything but 401* as a working key, so a rate limit or a Kinsta outage showed a green check. It doesn't any more.

Retries on API calls follow the shared provider rule (`Modules\Core\Support\IdempotentRetry`): a 429 retries for any method, 5xx and connection errors retry only for `GET`/`HEAD`, other 4xx never retry — so an SSH password generation or restore `POST` is never sent twice.

## Companion install details

`KinstaCompanionInstaller` uploads the Companion tarball over SSH, extracts it into `wp-content/plugins/clockwork-companion` (removing any legacy `mu-plugins` copy left by very old builds) and activates it with `wp plugin activate`. The configured WP path is resolved to an **absolute** path before the script changes directory — previously a relative path made activation fail silently, so a fresh install landed on disk but never activated. A failed activation now prints a `WARN:` line instead of being swallowed.

When the shared secret is written to the site's options table, the follow-up `wp cache flush` is best-effort: once the database write succeeded the site holds the new secret, and failing the whole step on a flush error (no object cache, say) used to make Control throw away a secret the site was already using.

## Endpoints we call

Base URL `https://api.kinsta.com/v2`.

| Method | Path | Purpose |
|---|---|---|
| GET | `/sites` | `KinstaCheck`'s probe — see the key-check notes above. Also lists sites when a `company` id is supplied (not collected as a credential today). |
| GET | `/sites/{id}/environments` | Environments belonging to a site. |
| GET | `/sites/environments/{id}` | A single environment's detail — also where `sshConnectionInfo()` looks for SSH host/port/username (unconfirmed shape, see above). |
| GET | `/sites/environments/{id}/domains` | Domains attached to an environment. |
| GET | `/sites/environments/{id}/backups` | Backup history, newest first. Not wired into any report command yet. |
| POST | `/sites/environments/{id}/restore/{backupId}` | Restore from a backup — async; Kinsta returns an `operation_id` to poll, not implemented here since no caller needs it yet. |
| POST | `/sites/environments/{id}/ssh/set-status` | Toggle SSH on/off for an environment. |
| POST | `/sites/environments/{id}/ssh/generate-password` | Mint a fresh SSH password (replaces the current one). Called once per environment and kept — see above. |
| POST | `/sites/environments/{id}/ssh/set-allowed-ips` | Restrict SSH to an IP allowlist. Not called by anything today — kept for future use (e.g. a one-time setup command allowlisting this app server's outbound IP). |

## Files

- `modules/Kinsta/src/KinstaClient.php` — the REST client (Bearer auth, sites/environments/backups/SSH-management).
- `modules/Kinsta/src/KinstaReadOnlyException.php` — thrown when mutating operations are attempted in View-Only mode.
- `modules/Kinsta/src/Commands/KinstaTest.php` (`app/Console/Commands/KinstaTest.php`) — verification CLI command (`clockwork:kinsta-test` / `clockwork:test-kinsta`).
- `modules/Kinsta/src/KinstaSshCommandRunner.php` — `Modules\Core\Contracts\SiteCommandRunner` adapter resolving connection details via `KinstaClient::sshConnectionInfo()` and authenticating with the configured password or the one kept by `KinstaSshPasswordStore`.
- `modules/Kinsta/src/KinstaSshPasswordStore.php` — keeps one generated SSH password per environment (encrypted in `app_settings`), regenerating it only when it stops working.
- `modules/Kinsta/src/KinstaCompanionInstaller.php` — installs and activates the Companion plugin over that same SSH transport, same shape as `WPEngineCompanionInstaller`.
- `modules/Kinsta/src/KinstaHostingProvider.php` — the `HostingProvider` adapter. `CAP_SSH` is `false` **despite Kinsta having real per-environment SSH** — the capability's own contract docblock ties it specifically to `server_id` being populated, which Kinsta sites never have (same as WP Engine). `panelUrl()` returns `null` (no confirmed MyKinsta deep-link pattern).
- `modules/Kinsta/src/KinstaCheck.php` — diagnostics probe (the `GET /sites` key check).
- `modules/Kinsta/src/KinstaServiceProvider.php` — registers the client/SSH-runner/Companion-installer bindings, manifest, `HostingProvider`, and diagnostics check.
- Config: `config/clockwork.php` → `kinsta` key.
- Site identifier: `sites.kinsta_environment_id` (unique, nullable) — see the `2026_09_03_014554_add_wpengine_kinsta_cloudways_fields_to_sites` migration.
