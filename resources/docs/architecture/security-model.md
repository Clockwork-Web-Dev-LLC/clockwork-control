---
title: Security model
section: Architecture
order: 50
updated: 2026-12-01
author: Aaron Reimann
tags: [architecture, security, auth, secrets, pressable, tls, ssh, roles]
tracks: [app/Http/Controllers/Auth/**, app/Http/Controllers/UsersSettingsController.php, app/Http/Controllers/MaintenanceController.php, app/Http/Controllers/SitesController.php, app/Http/Controllers/SiteScreenshotController.php, app/Http/Middleware/**, bootstrap/app.php, app/Services/Companion/**, app/Services/Ssh/**, app/Services/Maintenance/DatabaseDumper.php, app/Services/Screenshots/SiteScreenshotService.php, app/Services/Sites/WpConfigExtractor.php, app/Services/Sites/SiteMySqlClient.php, app/Services/Telemetry/TelemetryPayloadBuilder.php, app/Support/SsrfGuard.php, app/Console/Commands/CompanionTlsCheck.php, app/Console/Commands/SshAcceptHostKey.php, app/Console/Commands/RemoveWpConfigBackups.php, app/Console/Commands/MigrateSiteScreenshots.php, app/Console/Commands/DetectLoginProtectionLoss.php, modules/AiRemedy/src/Services/OpenRouterClient.php, modules/AiRemedy/src/Services/ServerTelemetryCollector.php, modules/BackupRelay/src/Services/BackupArchiveEnumerator.php, modules/Pressable/src/**, config/clockwork.php, config/session.php]
---

How we protect a database that holds the SSH and WP-DB credentials for the SSH-managed fleet, plus account-wide API credentials for hosts like Pressable (no SSH — see [Integrations → Pressable](/docs/integrations/pressable) for that provider's different trust model). The short version: defense in depth — a loopback-only app server behind a Cloudflare Tunnel, an allowlist plus two roles for humans, HMAC for plugin calls, verified TLS and pinned SSH host keys for the channels out, encrypted-at-rest credentials, and secrets kept off command lines.

## Threat model in one paragraph

The DB is the highest-value target on the host: SSH private keys and sudo passwords for every server, MySQL credentials for every WordPress site, the per-site Companion HMAC secrets, and the hosting-provider API credentials. We assume an attacker who can reach the public hostname, an attacker on the network path between Control and a site, an attacker who steals an API token from the env, a signed-in operator who shouldn't be able to change fleet configuration, and an attacker who compromises a single managed WordPress site. Each gets a different bounded blast radius.

## Network posture

This is **not** a LAN-only app any more, and the older docs that said so were wrong.

- The app server (`php artisan serve` under launchd, or php-fpm) listens on `127.0.0.1` only. **`cloudflared` (Cloudflare Tunnel) is the way in from outside**: it connects to the app over plain HTTP on loopback and publishes it on a public Cloudflare hostname. `bootstrap/app.php` trusts `X-Forwarded-*` headers from `127.0.0.1`/`::1` only, so `url()` reports `https://` and the real host once traffic arrives through the tunnel.
- So the login page, the OAuth callbacks and the installer routes are reachable from the internet. That's why the login error is generic, why the installer fails closed, and why `/dev-login` needs an explicit flag (all below). Putting Cloudflare Access in front of the tunnel hostname is a cheap extra layer we recommend; the app doesn't depend on it.
- **Public, unauthenticated routes** (by design): `/login`, the OAuth redirect/callback pairs (`throttle:10,1`), `/install/*` (until installed, see below), `/reports/view/{token}` (a client report by its unguessable token, `throttle:60,1`, sent with `X-Robots-Tag: noindex` and `Referrer-Policy: no-referrer`; superseded reports 404), `/privacy`, `/terms`, `/sms-opt-in`, `/up`. Laravel's built-in `/storage/{path}` route answers only validly signed temporary URLs. Everything else needs a signed-in, non-revoked user.
- Outbound calls are HTTPS to known third parties (cloud and hosting providers, Cloudflare, Bill.com, chat/SMS/mail services, GTmetrix, PageSpeed Insights, the threat-intel and malware-scan services, OpenRouter when AiRemedy is on, the Companion sites themselves, and Control's anonymous telemetry endpoint).
- **Anonymous usage telemetry is on by default** (`CLOCKWORK_TELEMETRY_ENABLED`, weekly, viewable and one-click opt-out on `/settings/maintenance`). `TelemetryPayloadBuilder` sends `schema_version: 2`: a random install ID, the site and server counts **as ranges** (`0`, `1-5`, `6-25`, `26-100`, `101-500`, `500+`), and the enabled module IDs with a range each. No exact counts, domains, IPs, emails or database contents.

### What goes to OpenRouter (AiRemedy)

When AiRemedy is enabled, `OpenRouterClient` sends the LLM a diagnostic snapshot per incident: server hostname, uptime/load/memory/disk, the top CPU and memory processes, service states, a capped excerpt of recent error-log lines and raw probe output, and the list of WordPress sites on that server (**domain, site user, docroot path**) so it can propose correctly scoped wp-cli commands. For a site-down incident it also gets the domain, the HTTP status and the probe error. Before anything leaves, `ServerTelemetryCollector::sanitizeOutput()` redacts bearer tokens, `-p`/`--password`-style flags, `password=`/`secret=`/`token=` pairs, `*_PASS`/`*_PWD`/`*_SECRET` env assignments, basic/digest auth headers, `user:pass@` in URLs, password-reset keys, `sk-…` API keys and PEM private keys (redaction runs before truncation). All untrusted text goes into the prompt inside a delimiter with a random per-request suffix, JSON-encoded with `<`/`>` escaped, so log content can't close the block and pose as instructions. Whether domains and site users should be sent at all is an open product decision — turn AiRemedy off if that's a problem for you.

## Physical & host security

- **The DB holds ciphertext; `.env` on the same disk holds the key that reads it.** `servers.ssh_private_key`, `servers.ssh_password`, `sites.db_password` and `sites.companion_secret` are `Crypt`-cast (AES-256, derived from `APP_KEY`) — safe against someone who steals *only* a database dump. But whoever walks off with the machine has both halves.
- **Run this on a desktop, not a laptop.** One stolen device would hand over SSH keys and passwords for the entire fleet.
- **If a portable machine is unavoidable**, full-disk encryption plus a locked screen and a real login password are the floor, not the solution.
- **Never bind the app server to a public interface** (no port-forwarding, no `php artisan serve --host 0.0.0.0`). The tunnel is the only way in, and it terminates on loopback.
  - **One exception, off by default: Claude access.** If an admin turns it on at Settings → Claude access, a public hostname may expose `/mcp`, `/oauth/*`, `/.well-known/oauth-*` and the login pages, and nothing else. `/mcp` needs a per-user token and re-checks on every call that the user is still active. New things to protect: the signing key in `storage/oauth-private.key`, the Claude client secret, and people's tokens (revoked with the user). See [Claude access](/docs/features/claude-access).

## Human auth

- **Local passwords and allowlisted OAuth.** Email/password login is always available; Google, GitHub and Microsoft Entra ID sign-in come from the `AuthGoogle`/`AuthGitHub`/`AuthMicrosoft` modules, all sharing `App\Services\Auth\OAuthLoginHandler`. A provider's button only shows once it's configured.
- **One generic failure.** `POST /login` (`throttle:5,1`) answers every failure — unknown address, wrong password, revoked account, SSO-only account — with the same "Invalid email or password." For an unknown or password-less account it still runs a hash check against a cached dummy hash, so response time doesn't reveal which addresses are on the allowlist. The specific reason is written to the action log, not shown.
- **The `users` table is the allowlist.** A row exists ⇒ allowed; `revoked_at IS NULL` ⇒ active. No auto-provisioning.
- **Bootstrap and recovery**: `clockwork:add-user <email> [--name=] [--password=] [--role=]` and `clockwork:set-password <email> [--password=]`.
- **Revoke and password change kill live sessions.** `User::invalidateSessions()` cycles `remember_token` and deletes that user's `sessions` rows. `EnsureUserIsActive` (`active`) re-checks `revoked_at` on every web request, core and module routes alike.
- **Sessions are encrypted at rest.** `SESSION_ENCRYPT` defaults to `true` in `config/session.php` (the installer writes database sessions). If your `.env` didn't set it before, everyone gets logged out once on the deploy that switches it on.
- **Secrets never come back as old input.** `bootstrap/app.php`'s `dontFlash` list plus the `ScrubSecretsFromOldInput` middleware strip anything that looks like a password, secret, token, API key, private key or credential field from flashed form input, including run-time names like `cred_*` and `value_*`. Forms don't render stored secrets (the SSH password field is always blank; leave it blank to keep the stored value).
- **`/dev-login` is triple-gated.** `DevLoginController` 404s unless `APP_ENV=local` **and** `CLOCKWORK_DEV_LOGIN_ENABLED=true` **and** the request is un-proxied loopback (`127.0.0.1`/`::1`, no `X-Forwarded-*`). The env name alone isn't enough because a real install can run with `APP_ENV=local` behind the tunnel. `?redirect=` only accepts same-origin paths.

### Roles: the admin/operator boundary

`users.role` is `admin` or `operator` (installer and `clockwork:add-user` default to admin; Add User on `/settings/users` defaults to operator). The `admin` route middleware (`EnsureUserIsAdmin`) enforces the line; its docblock is the source of truth:

> **ADMIN ONLY** — anything that:
> - changes fleet or server configuration (settings pages, thresholds, monitoring intervals, ignore/inactive/auto-ban toggles, server tags, enrolling or archiving a site, module on/off);
> - changes security posture (Gatekeeper, Companion TLS verification, manual bans and unbans, allowlisting or acknowledging a security finding, site maintenance mode);
> - manages users, credentials, alert recipients or integrations (the allowlist, SSH and API credentials, Companion install and secret rotation, pulling DB credentials off a server, notification recipients and report-schedule recipients);
> - deletes records (servers, clients, tags, templates, schedules, permanent comment deletion);
> - runs a root-level action on a server (apt upgrades, reboots, fail2ban provisioning, restores, code snippets, AI remediation commands).
>
> **OPERATOR** (any active signed-in user) — viewing everything, plus routine site-level work: plugin/theme/core updates, cache flushes, on-demand scans and re-checks, contact-form tests, SSO login to a site, approving or dismissing individual review-queue entries, generating and sending client reports, work logs, notes, creating tags.
>
> When a new route does not clearly fit the operator list, put it behind `admin`.

`tests/Feature/Security/RouteRoleBoundaryTest.php` fails for any state-changing route that is neither behind `admin` nor on that test's operator allow-list, so every new route is a deliberate choice. For endpoints that multiplex several actions, `admin.input:<field>,<value>…` (`EnsureUserIsAdminForInput`) requires admin only for the listed values (e.g. permanent delete in comment moderation). Views hide admin-only controls behind `auth()->user()?->isAdmin()`, but the middleware is what enforces it.

### Users settings page (`/settings/users`, admin-only)

- **`store`** (`POST /settings/users`) adds a new allowlist row. **It never changes an active account**: re-submitting an email that's already on the allowlist leaves name, password and role untouched and just says so (it used to overwrite them and could silently demote an admin). A *revoked* row with that email is restored with the details given. Logs `TYPE_USER_ADDED` / `TYPE_USER_RESTORED`.
- **`updatePassword`**, **`revoke`**, **`restore`**, **`destroy`** — each audited. Revoking or deleting yourself is refused, as is removing the last active admin.

All of these go through `ActionLogger` with the acting admin as `actor`.

## The installer stays shut

`/install/*` sits outside the auth gate and is guarded by `EnforceInstallerGate`:

- Once `storage/installed` exists, every installer route 404s.
- If the sentinel is gone but the database has active users, the gate re-writes the sentinel and keeps the installer shut.
- **Fails closed**: if the sentinel is gone *and* the database is unreachable *and* the environment looks installed (database sessions or cache, or a DB password set), the app answers 503 instead of opening an unauthenticated installer someone could point at their own database.
- Reopening is deliberate: `php artisan clockwork:installer:reopen` prints a one-time `/install?reopen_token=…` URL.
- The installer never echoes stored secrets back (blank password fields keep the existing value) and never shows exception text to the visitor.

## Browser-side hardening

`SetSecurityHeaders` adds to every `web` response (a response that sets its own value keeps it):

| Header | Value |
|---|---|
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `X-Frame-Options` | `SAMEORIGIN` |
| `Content-Security-Policy` | `frame-ancestors 'self'` (only this directive; inline Alpine needs scripts unrestricted) |
| `Permissions-Policy` | camera, microphone, geolocation, payment, USB etc. all `()` |
| `Strict-Transport-Security` | `max-age=31536000`, HTTPS requests only |

`X-Powered-By` is removed. `confirm()` dialogs are built with `@js()` so a site or server name with quotes can't break out of the handler.

**Site screenshots are private.** They live on the private `local` disk and are served by `GET /sites/{site}/screenshot` (`SiteScreenshotController`, signed-in users only, `Cache-Control: private`). They used to sit at a guessable `/storage/screenshots/{id}.jpg` that enumerated the client list. After upgrading, run `php artisan clockwork:migrate-site-screenshots` (dry run) and then `--apply` to move old public copies and delete them.

## App-side encrypted columns

`servers.ssh_private_key`, `servers.ssh_password`, `sites.db_password`, `sites.companion_secret` are `Crypt`-cast. Never log them, never render them. **Re-generating `APP_KEY` breaks them in place** — use `APP_PREVIOUS_KEYS` if you ever must rotate.

## Outbound API tokens

| Token | Scope | Notes |
|---|---|---|
| `CLOCKWORK_DIGITALOCEAN_TOKEN`, Hetzner, Vultr, Linode, Azure | Read | Monitoring and IP matching. Never provisions or destroys. |
| `CLOCKWORK_SPINUPWP_TOKEN` | Read | Inventory import. |
| `CLOCKWORK_CLOUDFLARE_API_TOKEN` / `CLOCKWORK_CLOUDFLARE_WRITE_TOKEN` | Read / writes | Reads (diagnostics) use the API token; WAF, rate-limit, redirect and cache-purge writes go through `CloudflareClient::writeClient()`, which uses the write-token setting. Setting both to the same token with the needed permissions is fine — see [Integrations → Cloudflare](/docs/integrations/cloudflare). |
| `CLOCKWORK_DO_SPACES_KEY/SECRET` | Bucket | List/read pattern for backup history. |
| Bill.com credentials | Account login | Read-only sync; Control doesn't write to Bill.com. |
| `CLOCKWORK_PRESSABLE_CLIENT_ID/SECRET` | Account-wide | Can run commands on every Pressable site. Treat like an SSH key. The bearer token is only ever sent to the Pressable API host. |
| `CLOCKWORK_CLOUDWAYS_API_KEY` | Account-wide | Command execution through Cloudways' API — same caveat. |
| `CLOCKWORK_WPENGINE_SSH_PRIVATE_KEY` / `CLOCKWORK_KINSTA_SSH_PASSWORD` | Real SSH | Separate credential store, used only to install Companion on those hosts. |

## Companion plugin auth

Companion is a regular WordPress plugin (in `wp-content/plugins/clockwork-companion`, top-level **Clockwork** admin menu) exposing signed REST endpoints under `/wp-json/clockwork/v1/`. Auth is HMAC-SHA256 with a per-site 256-bit secret, encrypted at rest in Control and stored in `wp_options` (or pinned by a `CLOCKWORK_COMPANION_SECRET` constant) on the site.

Signature payload: `METHOD\n/wp-json/clockwork/v1<route>\nTIMESTAMP\nBODY`, with `X-Clockwork-Signature`, `X-Clockwork-Timestamp`, and `X-Clockwork-Signature-V2` when there are query params. 5-minute replay window; mutating requests are single-use. POST bodies are sent byte-exact. Full protocol on [Architecture → Companion plugin](/docs/architecture/companion-plugin).

Channel rules Control enforces on its side:

- **Mutating requests are sent once.** No resend on a non-JSON 2xx, no retry after a timeout or HTTP error (a retry could repeat a rotation or an update). Read retries are re-signed.
- **Secret rotation is two-phase.** The new secret must be 64 hex characters, and Control confirms the site is answering with it before it replaces the stored one.
- **SSO links are rebuilt, not followed.** The magic link a site returns is parsed and rebuilt on the site's own host; backslashes, `user@` userinfo and unknown hosts are refused. The wp-admin fallback used by updates only logs in as an agency account (matched against the Agency Primary Hub domain).
- **Chat text from sites is defanged** — mentions, links and code fences in site-supplied strings are neutralised before they reach Mattermost/Slack.

### TLS certificate verification

The HMAC proves to the site that a request came from Control. Only the site's TLS certificate proves to Control that the *response* came from the site — and some responses carry credentials (`/secret/rotate` returns the new secret, `/sso/magic-link` a one-time admin login). Verification is **on by default** (`CLOCKWORK_COMPANION_VERIFY_TLS=true`). Without it, "authenticated HTTPS" would be only half true.

An origin with an incomplete intermediate chain fails validation even though browsers load it. Such a site can be exempted on its own with the **Verify TLS certificate** switch in the Companion card of its Settings tab (`PATCH /sites/{site}/companion/tls-verify`, admin-only, stored as `sites.companion_tls_verify`, every change in the action log). While a site is exempt:

- its other Companion calls go ahead unverified, so anyone on the path can read and forge them;
- **SSO login and HTTP secret rotation are refused** for it. Rotate over SSH (reinstall Companion) or fix the chain.

`php artisan clockwork:companion-tls-check` reports, per Companion site, whether its certificate validates (one unsigned request each, no credentials). `--site=` limits it to one site, `--disable-failing` exempts the failures, `--enable-passing` turns verification back on for exempt sites that now pass. Run it right after upgrading.

### SSRF guard

Anything Control fetches from a URL it doesn't control (a site's own domain, an RDAP referral, cert and canary probes) goes through `App\Support\SsrfGuard`: A and AAAA are resolved separately, private/loopback/link-local/reserved answers (including DNS64-mapped ones) are refused, and `pinnedOptions()` hands the checked addresses to cURL via `CURLOPT_RESOLVE`, so a DNS-rebinding answer at connect time can't redirect the request. Redirect hops are re-checked. `CLOCKWORK_ALLOW_PRIVATE_HOSTS=true` disables the private-address check for lab setups only.

### Companion-side defense in depth

- HMAC failure rate limit and audit log on the site; valid signatures are never rate-limited.
- SSO nonce ceiling (refuses to mint past 100 active).
- Admin pages: the parent **Clockwork** menu is visible to `manage_options` users; agency-only tools (Gatekeeper, connection key, the Unlock hub) are gated on agency identity and fail closed with a 403.
- Two-factor governance, the `CLOCKWORK_2FA_DISABLE` rescue constant, and the standalone Connection Key pairing are covered on [Architecture → Companion plugin](/docs/architecture/companion-plugin) and [Features → Clockwork Renegade](/docs/features/clockwork-renegade).
- **Never flash the secret back.** `SitesController` strips `companion_secret` and `connection_key` from old input; handshake failures show a generic "could not connect".

### Backup archives

- Companion uploads to presigned S3 PUT URLs; IAM credentials never touch WordPress. Companion refuses non-public, non-HTTPS or redirecting upload/download URLs and CR/LF in headers.
- **Control's archive listings no longer carry presigned download links** (they used to hand any signed-in user a 24-hour S3 URL). Listings go through `BackupArchiveEnumerator::forSiteListing()`, which links admins to the admin-only, audited download route. The nightly `/backups-report` push to a site's own wp-admin still includes presigned links for that site's archives — that's the client's own data.
- `BackupArchiveEnumerator::belongsToSite()` is the single gate for "this S3 key belongs to this site" (prefix match, `..` and sibling-domain prefixes refused) on every download, sidecar lookup, restore stage and `clockwork:backup-restore --phase=stage`.

### Pressable transport

Pressable logs every command verbatim for ~30 days, so `PressableCompanionInstaller` uses **bootstrap-then-rotate**: a throwaway secret goes through the logged command, then `rotateSecret()` swaps in the real one over verified HTTPS. A timed-out bootstrap write is reconciled and the rotated secret is confirmed before the install counts. See [Integrations → Pressable](/docs/integrations/pressable).

## SSH

- Auth precedence: per-server stored key → local default key (`CLOCKWORK_SSH_KEY_PATH`) → per-server password. Hostnames are validated before connecting.
- **Host keys are pinned (trust on first use).** The first successful login records the server's host key fingerprint on the `servers` row; every later connection must present the same key **before any credential is sent**. A mismatch throws `SshHostKeyMismatch` and logs it. If you rebuilt or re-keyed the server, verify the fingerprint on the box and run `php artisan clockwork:ssh-accept-host-key {server} --fingerprint=SHA256:…` (`--forget` clears the pin so the next connection re-pins). Every acceptance is logged.
- **Secrets stay off command lines.** The sudo password goes to the remote process on **stdin** (`SshClient::execPrivileged()`), never in argv or `ps` output. A site's MySQL credentials reach `mysql` in a temporary `--defaults-file` that travels over stdin (`SiteMySqlClient`). The Companion secret goes to `wp db query` on stdin. Control's own DB backup (`DatabaseDumper`) runs `mysqldump` from an argv array without a shell, with the password in `MYSQL_PWD` in its own environment.
- **wp-config.php is read and written only as the site's own system user** (validated user name), never as root or the deploy user, and the resolved file must sit inside that site's WordPress directory (or one level above it). No `wp-config.php.clockwork-bak` copy is left behind any more; older versions left world-readable ones in docroots — find and remove them with `php artisan clockwork:remove-wp-config-backups` (dry run, `--server=` to limit) then `--delete`.
- **fail2ban sudoers is narrow**: `/etc/sudoers.d/clockwork` grants only `fail2ban-client status`, `status clockwork`, `reload clockwork`, `get clockwork ignoreip`, `set clockwork banip *` and `set clockwork unbanip *`. An unrestricted `fail2ban-client` grant is effectively root. Servers provisioned by older versions get the narrowed file on their next provisioning run.

WP Engine and Kinsta use a separate SSH path (`modules/Core/src/Support/SshConnector.php`) with per-environment env credentials, only to install Companion.

> [!IMPORTANT]
> The stdin-password and host-key-pinning changes were verified against a fake SSH connection only. Before trusting them fleet-wide, run one server update, one wp-config read and one fail2ban provision against a single real server.

## Detecting lost login protection

`clockwork:detect-login-protection-loss` (daily 06:45 ET) alerts — chat events `login_protection_lost` / `login_protection_restored` — when a site that should be running Gatekeeper has no login limiter at all (e.g. a Companion release that stopped advertising the `gatekeeper` capability). The current set shows on Issues as **Login Protection Lost**. See [Features → Gatekeeper](/docs/features/gatekeeper).

## App database backups (`/settings/maintenance`)

`downloadBackup()` streams a gzipped `mysqldump` of Control's own DB straight to the browser via `DatabaseDumper` (no temp file, no shell, password in the child's environment). It's the single most valuable file an attacker could get — ciphertext of every credential — so downloads are admin-only and logged as `TYPE_BACKUP_DOWNLOADED`. Treat a downloaded copy like `.env`.

## Don't do these

- Don't bind the app server to anything but loopback; let the tunnel publish it.
- Don't set `CLOCKWORK_DEV_LOGIN_ENABLED=true` on anything but a laptop.
- Don't log decrypted credentials. `ActionLogger` is generic JSON — sanitize first.
- Don't put a secret on a remote command line; use the stdin helpers.
- Don't turn off Companion TLS verification globally to fix one site; exempt that site.
- Don't run `php artisan migrate:fresh` against a real DB.
- Don't push a long-lived Companion secret through Pressable's command API.
- Don't flash `companion_secret` or a Connection Key into old input, Blade or Alpine state.
- Don't add a state-changing route without deciding admin vs operator.
