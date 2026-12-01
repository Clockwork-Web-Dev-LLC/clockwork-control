---
title: Environment variables
section: Reference
order: 40
updated: 2026-12-01
author: Aaron Reimann
tags: [reference, configuration, env]
tracks: [.env.example, config/clockwork.php, config/services.php, config/session.php, config/filesystems.php, app/Support/EnvCredentialManager.php, app/Support/CredentialResolver.php]
---

Every `CLOCKWORK_*` variable plus the standard Laravel ones we actually care about. The **Default** column is the default in code (`config/clockwork.php`, `config/services.php`, `config/session.php`, `config/filesystems.php`) — what you get when the variable isn't set at all. `.env.example` sometimes sets a different value for local development; where that matters it's called out. Most things work with the variable empty: the feature just short-circuits.

## Where credentials actually come from

Two stores, one lookup order:

- **Settings → Integrations** (`/settings/integrations`, admin-only) saves credentials **encrypted in the database** (`integration_credentials`). `CredentialResolver` checks the database first and falls back to `config()` — i.e. the env var — only when nothing is stored there.
- **Setup** (`/setup`) and **Settings → API limits** (`/settings/integrations/{service}/limits`) write the env var into `.env` through `EnvCredentialManager`, which rewrites the file atomically under one lock (`EnvFileWriter`), strips embedded newlines so a pasted value can't inject a second variable, updates the running process's config, and deletes any database copy so `.env` is the single source for that field.

On a fresh install (zero servers, zero sites) admins land on **Setup**. See [Features → Fleet Integrations Setup](/docs/features/setup-checklist).

After editing `.env` by hand, run `php artisan config:clear` (or restart PHP-FPM / the queue worker) — cached config won't see it otherwise.

## Laravel core

| Variable | Default | Notes |
|---|---|---|
| `APP_NAME` | `Laravel` (`.env.example`: `Clockwork Control`) | Shown in mail From name and cookie/cache prefixes. |
| `APP_ENV` | `production` (`.env.example`: `local`) | `local` no longer opens `/dev-login` on its own — see `CLOCKWORK_DEV_LOGIN_ENABLED`. |
| `APP_KEY` | empty | `php artisan key:generate` once. Changing it without the old key in `APP_PREVIOUS_KEYS` breaks every encrypted column (SSH keys, DB passwords, Companion secrets, stored integration credentials). `.env.example` ships no fallback key. |
| `APP_PREVIOUS_KEYS` | empty | Comma-separated old keys, still accepted for decryption. Put the old key here when rotating, then run `clockwork:reencrypt-secrets`. |
| `APP_DEBUG` | `false` (`.env.example`: `true`) | Never `true` on an instance reachable from outside (a Cloudflare Tunnel hostname counts). |
| `APP_URL` | `http://localhost` | Used for absolute links (callbacks, report links). |
| `DB_*` | `mysql`, `127.0.0.1:3306`, `clockwork`, `root`, empty password (`.env.example`) | Standard Laravel. The installer refuses to continue if it can't reach the database. |
| `SESSION_DRIVER` | `database` (`.env.example`: `file`) | |
| `SESSION_LIFETIME` | `120` | Minutes. |
| `SESSION_ENCRYPT` | **`true`** | Session payloads are encrypted. Changed from Laravel's `false` in November 2026: an install that didn't set it logs everyone out once on the deploy that picks it up. |
| `SESSION_SECURE_COOKIE` | unset | Set `true` when served over HTTPS (e.g. behind the Cloudflare Tunnel). |
| `SESSION_SAME_SITE` | `lax` | |
| `QUEUE_CONNECTION` | `database` (`.env.example`: `sync`) | Production runs `database` with the launchd/systemd worker that `clockwork:ensure-queue-worker` watches. |
| `CACHE_STORE` | `database` (`.env.example`: `file`) | Locks (site update locks, self-update lock) need a store that supports atomic locks — `database`, `file` and `redis` all do. |
| `FILESYSTEM_DISK` | `local` | Site screenshots live on the private `local` disk, served by `/sites/{site}/screenshot`. |

Everything else Laravel reads (`LOG_*`, `REDIS_*`, `MEMCACHED_*`, `MAIL_HOST`/`PORT`/`USERNAME`/`PASSWORD`, `AWS_ENDPOINT`, …) behaves exactly as in a stock Laravel 13 app.

## Development & safety switches

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_DEV_LOGIN_ENABLED` | `false` | Passwordless `/dev-login`. Needs this flag **and** `APP_ENV=local` **and** a loopback request. A real install can run with `APP_ENV=local` behind a tunnel, so `local` alone must never open it. |
| `CLOCKWORK_ALLOW_PRIVATE_HOSTS` | `false` | Lets outbound requests (uptime probes, Companion calls, certificate and canary probes) resolve to private/loopback addresses. Off = SSRF guard on. Turn on only for a LAN/homelab/staging setup. |
| `CLOCKWORK_DEMO_MODE` | `false` | Interlock for the marketing-screenshot tooling: screenshot Dusk runs refuse to run without it, and the anonymised-snapshot export refuses to run with it. |
| `CLOCKWORK_CARE_PLANS_ENABLED` | `true` | `false` treats every site as covered (maintenance, update loops, scans) and hides care-plan badges/cards. |

## Mail

| Variable | Default | Notes |
|---|---|---|
| `MAIL_MAILER` | `log` | Flip to `mailgun` once SPF/DKIM are set on the sending domain. |
| `MAILGUN_DOMAIN`, `MAILGUN_SECRET` | unset | Required when `MAIL_MAILER=mailgun`. |
| `MAILGUN_ENDPOINT` | `api.mailgun.net` | `api.eu.mailgun.net` for the EU region. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `hello@example.com`, `APP_NAME` | |

## Sign-in providers

| Variable | Default | Notes |
|---|---|---|
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | unset | Create at `console.cloud.google.com/apis/credentials`. Can also be stored under Settings → Integrations. |
| `GOOGLE_REDIRECT_URI` | unset | Must match the Google Console entry exactly (e.g. `https://control.example.com/auth/google/callback`). |
| `GOOGLE_HD` | unset | Optional Workspace domain pin. |

GitHub and Microsoft sign-in (the `AuthGitHub` / `AuthMicrosoft` modules) are configured under **Settings → Integrations** and read from the database. The Setup wizard can write `GITHUB_CLIENT_ID`/`GITHUB_CLIENT_SECRET` and `MICROSOFT_CLIENT_ID`/`MICROSOFT_CLIENT_SECRET`/`MICROSOFT_TENANT_ID` into `.env`, but `config/services.php` has no entries for them, so those `.env` values are **not** read at boot — store them under Integrations. Microsoft sign-in needs a real directory (tenant) ID: `common`, `organizations` and `consumers` are refused outside the test suite.

Local email + password accounts (`clockwork:add-user --password=`, `clockwork:set-password`) work with no provider configured at all. A provider's button only renders once its credentials are configured. The allowlist is the `users` table whichever way someone signs in — see [Architecture → Security model](/docs/architecture/security-model).

## Cloud providers

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_DIGITALOCEAN_TOKEN` | unset | Personal Access Token. `poll-servers` / `reconcile-provider` for DO servers. |
| `CLOCKWORK_DIGITALOCEAN_BASE_URL` / `_TIMEOUT` | `https://api.digitalocean.com/v2` / `15` | |
| `CLOCKWORK_HETZNER_TOKEN` | unset | Per-project token; read-only scope is enough. |
| `CLOCKWORK_HETZNER_BASE_URL` / `_TIMEOUT` | `https://api.hetzner.cloud/v1` / `15` | |
| `CLOCKWORK_AZURE_TENANT_ID` / `_CLIENT_ID` / `_CLIENT_SECRET` / `_SUBSCRIPTION_ID` | unset | All four or nothing (`AzureClient::isConfigured()`). The bearer token is shared across client instances. |
| `CLOCKWORK_AZURE_BASE_URL` / `_LOGIN_URL` / `_TIMEOUT` | `https://management.azure.com` / `https://login.microsoftonline.com` / `15` | |
| `CLOCKWORK_VULTR_API_KEY` | unset | Vultr has no metrics API — alive/dead and instance state only. |
| `CLOCKWORK_VULTR_BASE_URL` / `_TIMEOUT` | `https://api.vultr.com/v2` / `15` | |
| `CLOCKWORK_LINODE_TOKEN` | unset | Read-only Linodes scope. CPU-only metrics. |
| `CLOCKWORK_LINODE_BASE_URL` / `_TIMEOUT` | `https://api.linode.com/v4` / `15` | |

`poll-servers` is fine with a partial config — each server uses its own provider's client, and rows whose provider isn't configured are skipped. Providers that report instance state also feed `servers.provider_state` (off / suspended / locked), which raises the **Instance Not Running** issue.

## Managed WordPress hosts

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_SPINUPWP_TOKEN` | unset | |
| `CLOCKWORK_SPINUPWP_BASE_URL` / `_TIMEOUT` | `https://api.spinupwp.app/v1` / `15` | |
| `CLOCKWORK_SPINUPWP_VIEW_ONLY` (or `SPINUPWP_VIEW_ONLY`) | `false` | Blocks API writes, SSH execution and Companion deploys. |
| `CLOCKWORK_PRESSABLE_CLIENT_ID` / `_CLIENT_SECRET` | unset | OAuth2 client credentials. The bearer token is only ever sent to the Pressable API host. |
| `CLOCKWORK_PRESSABLE_AUTH_URL` / `_BASE_URL` / `_TIMEOUT` | `https://my.pressable.com/auth/token` / `https://my.pressable.com/v1` / `15` | |
| `CLOCKWORK_PRESSABLE_VIEW_ONLY` (or `PRESSABLE_VIEW_ONLY`) | `false` | |
| `CLOCKWORK_PRESSABLE_SECRET_RECONCILE_ATTEMPTS` | `6` | Companion install: when the bootstrap-secret write times out on our side, poll `/health` this many times to learn whether the site took it. |
| `CLOCKWORK_PRESSABLE_SECRET_RECONCILE_INTERVAL` | `10` | Seconds between those polls. |
| `CLOCKWORK_WPENGINE_API_USER_ID` / `_API_PASSWORD` | unset | Basic Auth REST credentials. |
| `CLOCKWORK_WPENGINE_BASE_URL` / `_TIMEOUT` | `https://api.wpengine.com/v1` / `15` | |
| `CLOCKWORK_WPENGINE_SSH_PRIVATE_KEY` / `_SSH_PRIVATE_KEY_PASSPHRASE` | unset | WP Engine's SSH gateway authenticates by key; command execution and Companion installs go over it. |
| `CLOCKWORK_WPENGINE_VIEW_ONLY` (or `WPENGINE_VIEW_ONLY`) | `true` | |
| `CLOCKWORK_KINSTA_API_KEY` | unset | |
| `CLOCKWORK_KINSTA_BASE_URL` / `_TIMEOUT` | `https://api.kinsta.com/v2` / `15` | |
| `CLOCKWORK_KINSTA_SSH_PASSWORD` | unset | Optional. Without it, Control generates one SSH password per environment, keeps it encrypted in `app_settings`, and regenerates it only when the environment stops accepting it (it used to regenerate on every command, breaking everyone else's saved credentials). |
| `CLOCKWORK_KINSTA_VIEW_ONLY` (or `KINSTA_VIEW_ONLY`) | `true` | |
| `CLOCKWORK_CLOUDWAYS_API_KEY` / `_EMAIL` | unset | Exchanged for an OAuth2 bearer token, shared across client instances. |
| `CLOCKWORK_CLOUDWAYS_BASE_URL` / `_TIMEOUT` | `https://api.cloudways.com/api/v2` / `15` | |
| `CLOCKWORK_CLOUDWAYS_VIEW_ONLY` (or `CLOUDWAYS_VIEW_ONLY`) | `true` | |
| `GRIDPANE_API_KEY` (or `CLOCKWORK_GRIDPANE_API_KEY`) | unset | The unprefixed name wins if both are set. |
| `GRIDPANE_BASE_URL` (or `CLOCKWORK_GRIDPANE_BASE_URL`) | `https://my.gridpane.com/oauth/api/v1` | Must be an `https://` URL on GridPane's own host — the client refuses to send the key anywhere else. |
| `GRIDPANE_TIMEOUT` / `GRIDPANE_VIEW_ONLY` (or `CLOCKWORK_` prefixed) | `15` / `true` | |
| `TURNKEYWP_TOKEN` | unset | Sanctum token from an Owner account. |
| `TURNKEYWP_BASE_URL` / `_TIMEOUT` / `_VIEW_ONLY` | `https://app.turnkeywp.com/api/v1` / `15` / `false` | |
| `CLOCKWORK_IMPORT_SWEEP_MAX_FRACTION` | `0.25` | The SpinupWP and Pressable imports detach sites the provider no longer lists — but refuse to when the listing is empty, or when the sweep would detach more than this share of tracked rows **and** more than `CLOCKWORK_IMPORT_SWEEP_MIN_ROWS`. Raise it for one run to accept a real mass removal. |
| `CLOCKWORK_IMPORT_SWEEP_MIN_ROWS` | `3` | See above. |

## Cloudflare

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_CLOUDFLARE_API_TOKEN` | unset | The token everything uses — zone/WAF reads and the custom-rule writes. Give it the scopes listed in [Integrations → Cloudflare](/docs/integrations/cloudflare). |
| `CLOCKWORK_CLOUDFLARE_WRITE_TOKEN` | unset | Optional, separate token the client uses for rate-limiting rule writes (`clockwork:cf-rate-limit`) and URL cache purges. Without it those calls fail with a clear "write token is not configured" error; nothing else needs it. |
| `CLOCKWORK_CLOUDFLARE_BASE_URL` / `_TIMEOUT` | `https://api.cloudflare.com/client/v4` / `15` | |

## Backups (Spaces + relay)

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_DO_SPACES_KEY` / `_SECRET` | unset | S3-style HMAC pair, not the DO PAT. Settings-stored values are used for every read. |
| `CLOCKWORK_DO_SPACES_REGION` / `_BUCKET` | `nyc3` / empty | |
| `CLOCKWORK_DO_SPACES_PREFIX_TEMPLATE` | `{domain}/` | |
| `CLOCKWORK_BACKUP_RELAY_MODE` | `in_repo` | `in_repo` (Control archives itself) or `external_agent` (standalone droplet reads `targets.json`). |
| `CLOCKWORK_BACKUP_RELAY_DISK` | `s3-backup-relay` | Filesystem disk in `config/filesystems.php`. |
| `CLOCKWORK_BACKUP_RELAY_FREQUENCY` | `weekly` | Fleet default; per-site `sites.backup_relay_frequency` overrides. |
| `CLOCKWORK_BACKUP_RELAY_RETENTION_DAYS` | `90` | |
| `CLOCKWORK_BACKUP_RELAY_ARCHIVE_PREFIX` | `archives` | Key prefix for site archives inside the bucket. |
| `CLOCKWORK_BACKUP_RELAY_S3_PREFIX` | `_control/backup-relay` | Prefix for `targets.json` / `last-report.json` (external-agent mode). Must match the droplet's own control prefix. |
| `S3_BACKUP_RELAY_KEY` / `_SECRET` / `_REGION` / `_BUCKET` | falls back to `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_DEFAULT_REGION` (else `us-east-1`) / `AWS_BUCKET` | Dedicated credentials for the relay disk. |
| `S3_BACKUP_RELAY_URL` / `_ENDPOINT` / `_USE_PATH_STYLE_ENDPOINT` | fall back to `AWS_URL` / `AWS_ENDPOINT` / `AWS_USE_PATH_STYLE_ENDPOINT` (`false`) | For S3-compatible storage. |

See [Features → Backup relay](/docs/features/backup-relay).

## Bill.com

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_BILL_COM_ENABLED` | `false` | Master toggle; the Settings value wins when one is saved. |
| `CLOCKWORK_BILL_COM_USERNAME` / `_PASSWORD` / `_ORG_ID` / `_DEV_KEY` | unset | Credentials saved on the Bill.com settings page are used too. |
| `CLOCKWORK_BILL_COM_BASE_URL` / `_TIMEOUT` | `https://api.bill.com/api/v2` / `30` | |
| `CLOCKWORK_BILL_COM_CARE_PLAN_ITEM_REGEX` | `/care plan/i` | |
| `CLOCKWORK_BILL_COM_CUSTOMER_LINK_WINDOW_DAYS` | `1095` | |
| `CLOCKWORK_BILL_COM_CARE_PLAN_WINDOW_DAYS` | `400` | |
| `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_COUNT` | `3` | The care-plan sync refuses to switch off more sites in one run than the larger of this count or `…_MAX_OFF_SHARE` of the sites currently on a plan — a big drop is far likelier a partial Bill.com answer. Override once with `clockwork:sync-bill-care-plans --allow-mass-off`. |
| `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_SHARE` | `0.25` | See above. |

## Chat (Mattermost / Slack)

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_MATTERMOST_ENABLED` / `_WEBHOOK_URL` / `_CHANNEL` | `false` / unset / unset | Channel is a lowercase slug. |
| `CLOCKWORK_MATTERMOST_USERNAME` / `_ICON_EMOJI` | `Clockwork` / `:lock:` | |
| `CLOCKWORK_SLACK_ENABLED` / `_WEBHOOK_URL` / `_CHANNEL` | `false` / unset / unset | Independent of Mattermost — both can be on. Workflow and trigger webhook URLs are accepted as well as classic incoming webhooks. |
| `CLOCKWORK_SLACK_USERNAME` / `_ICON_EMOJI` | `Clockwork` / `:lock:` | |

Webhook URLs are kept out of logs and stored error messages. One failing channel no longer stops the others.

## SEO suite (Search Console, GA4, DataForSEO) and Claude access

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_SEO_GOOGLE_CLIENT_ID` | empty | OAuth client for the SEO module's own Google connection (`modules/Seo`). Normally entered on **Settings → Integrations → SEO** (stored encrypted); this is the fallback. Left empty, the module falls back to the Google login client, which only works if that client also lists `/seo/google/callback`. |
| `CLOCKWORK_SEO_GOOGLE_CLIENT_SECRET` | empty | Its secret. |
| `CLOCKWORK_SEO_GOOGLE_TIMEOUT` | `30` | Seconds, per Search Console or GA4 call. |
| `CLOCKWORK_SEO_DATAFORSEO_LOGIN` | empty | DataForSEO API login (from its API Access page). Fallback only: normally entered under SEO on Settings → Integrations. |
| `CLOCKWORK_SEO_DATAFORSEO_PASSWORD` | empty | The matching API password. Same fallback rule. |
| `CLOCKWORK_SEO_DATAFORSEO_SANDBOX` | `false` | `true` sends every DataForSEO call to its free sandbox: sample data, no charge, caps not applied. For a first try only. |
| `CLOCKWORK_SEO_DATAFORSEO_TIMEOUT` | `60` | Seconds to wait for a DataForSEO call. |
| `CLOCKWORK_SEO_RANK_FREQUENCY` | `weekly` | Default for how often tracked keywords are checked: `daily` or `weekly`. |
| `CLOCKWORK_SEO_RANK_DEPTH` | `30` | Default for how many Google results each rank check looks at: 10, 20, 30, 50 or 100. |
| `CLOCKWORK_SEO_PAGE_AUDIT_TIMEOUT` | `12` | Seconds to wait for a client page when auditing it. |
| `CLOCKWORK_SEO_SITE_AUDIT_FREQUENCY` | `monthly` | Default for how often every SEO client's site is crawled: `off`, `weekly` or `monthly`. |
| `CLOCKWORK_SEO_SITE_AUDIT_MAX_PAGES` | `500` | Default page cap for one crawl (100, 250, 500, 1000, 2000 or 5000). Also the most a crawl can cost. |
| `CLOCKWORK_SEO_AI_VISIBILITY_FREQUENCY` | `weekly` | Default for how often each client's AI visibility prompts are asked: `off`, `weekly` or `daily`. |
| `CLOCKWORK_MCP_LOCAL_USER` | empty | Email of the active Control user the local MCP server acts as (`php artisan mcp:start clockwork`, for Claude Code on the Control host). Empty means the server is not registered. See [Claude access](/docs/features/claude-access). |
| `CLOCKWORK_MCP_ALLOWED_ORIGINS` | `https://claude.ai,https://claude.com` | Browser origins allowed to call `/mcp`, comma separated. A request with no `Origin` header, which is how Claude's servers call, is not affected. The endpoint itself is turned on at **Settings → Claude access**, not here. |


## Twilio SMS

| Variable | Default | Notes |
|---|---|---|
| `TWILIO_ACCOUNT_SID` / `TWILIO_AUTH_TOKEN` / `TWILIO_FROM_NUMBER` | unset | From number in E.164. |
| `TWILIO_ENABLED` | `false` | Recipients and off-windows live at `/settings/notifications`. |
| `TWILIO_STORM_SITE_THRESHOLD` | `4` | Storm breaker: once this many other sites have been texted "down" inside the window, on-call gets one summary instead of a text per site; withheld pages go to `CLOCKWORK_ALERTS_EMAIL`. Counts outage incidents, not messages. |
| `TWILIO_CLIENT_STORM_SITE_THRESHOLD` | `4` | Separate breaker for client recipients, so a fleet-wide (or false) outage doesn't text every client. |
| `TWILIO_STORM_WINDOW_MINUTES` | `10` | |
| `CLOCKWORK_ALERTS_EMAIL` | unset | Operator fallback address (nightly update summary, withheld SMS pages, alerts with no on-call recipient). |

## Uptime prober

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_UPTIME_PROBER_FAILURE_RATIO` | `0.5` | When at least this share of a run's probes fail with no HTTP response (timeout, DNS, refused, TLS) **and** at least `…_MIN_SITES` failed that way, the run is inconclusive: no site changes state, no alerts, one "prober network problem" notice. Stops Control's own outage marking the fleet down. |
| `CLOCKWORK_UPTIME_PROBER_FAILURE_MIN_SITES` | `5` | See above. |
| `CLOCKWORK_UPTIME_CONTROL_URLS` | empty | Comma-separated URLs outside the fleet that should always answer. Checked only when a run has transport failures; if all of them fail too, the run is inconclusive regardless of the ratio. |
| `CLOCKWORK_UPTIME_PROBER_NOTICE_THROTTLE_MINUTES` | `60` | Minimum gap between two "prober network problem" chat notices. |
| `CLOCKWORK_UPTIME_PLAIN_403_IS_BLOCKED` | `true` | A 403 with no WAF/CDN/security-plugin signature (what an emptied docroot returns) is "probe blocked", not up. `false` = old behaviour, every 403 counts as up. |
| `CLOCKWORK_UPTIME_MAX_BODY_BYTES` | `2097152` (2 MB) | Bytes of each homepage kept in memory; the rest is read and discarded. Body checks look at the first 64 KB; a required keyword must appear within this much. |
| `CLOCKWORK_UPTIME_USER_AGENT` | `ClockworkControl/1.0` | Base User-Agent product token sent by the uptime prober (`CLOCKWORK_OPERATOR_CONTACT_EMAIL` is appended when set). Avoids generic scanner tokens like `Uptime` that trigger appliance WAF bot rules. |

## Updates

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_UPDATES_PLUGIN_IDENTITY_CHECK` | `true` | Before queueing a plugin update, ask wordpress.org whether the folder belongs to an unrelated directory plugin with the same slug. Themes are always checked; an unverifiable identity fails closed. |
| `CLOCKWORK_UPDATES_STALLED_QUEUE_MINUTES` | `30` | The stale-job reaper fails a long-pending update only when the update queue has made no progress for this long (or, on the database driver, when no queued job exists for it). Minimum 5. |
| `CLOCKWORK_UPDATES_MAX_SNAPSHOT_AGE_HOURS` | `6` | The nightly loop skips a site whose Companion snapshot is older than this, and any site that's down or in maintenance. |
| `CLOCKWORK_SERVER_UPDATE_MAX_MINUTES` | `45` | OS updates run detached on the server and are polled; stop polling after this long and report the job as still running. |
| `CLOCKWORK_SERVER_UPDATE_POLL_SECONDS` | `15` | Poll interval for the above. |

## SSH

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_DEFAULT_SSH_USER` | empty | Pre-filled SSH user for new servers and imports. Empty = no default; set the user per server. |
| `CLOCKWORK_DEFAULT_SSH_PORT` | `22` | |
| `CLOCKWORK_SSH_KEY_PATH` / `_KEY_PASSPHRASE` | unset | Local default private key. Per-server keys override. |
| `CLOCKWORK_SSH_CONNECT_TIMEOUT` / `_EXEC_TIMEOUT` / `_PREFLIGHT_TIMEOUT` | `10` / `30` / `2` | Seconds. |

Host keys are pinned on first connection; there's no env switch for that. A rebuilt server needs `clockwork:ssh-accept-host-key {server}`.

## Bans & login protection

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_BANS_MAX_LOCKOUTS_PER_SITE` | `200` | Most lockout rows accepted from one site in one pull. A site can report any IPs it likes (old plugin, compromised site), so rows past the cap are dropped and logged. |
| `CLOCKWORK_CONTROL_EGRESS_IPS` | empty | Control's own public egress IPs (IPv4/IPv6, comma-separated). Added to every jail's `ignoreip` and never banned, so a site can't get Control locked out of the fleet. Set this in production. |
| `CLOCKWORK_GATEKEEPER_UNLOCK_URL` | empty | Default "unlock" link on Gatekeeper lockout pages. Empty = no link unless one is set on the Gatekeeper settings page or per site. (There used to be a hard-coded default.) |

## Monitoring thresholds

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_CPU_RED_THRESHOLD` / `_CPU_YELLOW_THRESHOLD` | `90` / `70` | Percent. |
| `CLOCKWORK_MEM_YELLOW_THRESHOLD` / `_DISK_YELLOW_THRESHOLD` | `80` / `85` | |
| `CLOCKWORK_METRICS_WINDOW_MINUTES` | `15` | |
| `CLOCKWORK_SSL_RENEWAL_GRACE_HOURS` | `48` | |
| `CLOCKWORK_AUTO_IGNORE_PATTERNS` / `_AUTO_IGNORE_REASON` | empty / `Behind firewall — auto-flagged from name pattern` | Servers whose name matches a substring are auto-ignored on first import. |
| `CLOCKWORK_SERVER_DISPLAY_NAME_STRIP_SUFFIX` | empty | e.g. `.example.com` shows `web36.example.com` as `web36`. |
| `CLOCKWORK_SCHEDULED_JOBS_RETENTION_DAYS` | `30` | History kept by [Scheduled Jobs](/docs/features/scheduled-jobs-dashboard). |

## Performance & security scans

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_GTMETRIX_API_KEY` | empty | Primary Lighthouse engine. |
| `CLOCKWORK_GTMETRIX_REGION` / `_BASE_URL` / `_TIMEOUT` | `4` / `https://gtmetrix.com/api/2.0` / `120` | |
| `CLOCKWORK_GTMETRIX_POLL_INTERVAL` / `_POLL_MAX_ATTEMPTS` | `5` / `36` | A permanent HTTP error stops polling at once. |
| `CLOCKWORK_GTMETRIX_DAILY_CREDITS` | `10` | |
| `CLOCKWORK_PSI_API_KEY` / `_TIMEOUT` | empty / `90` | PageSpeed Insights fallback; also used for CrUX field data. The key is kept out of logs and stored errors. |
| `CLOCKWORK_GOOGLE_WEB_RISK_KEY` / `_GOOGLE_SAFE_BROWSING_KEY` | empty | Web Risk first; legacy Safe Browsing v4 only when Web Risk is empty. |
| `CLOCKWORK_URLHAUS_AUTH_KEY` / `_BLACKLIST_TIMEOUT` | empty / `10` | |
| `CLOCKWORK_SUCURI_BASE_URL` / `_TIMEOUT` | `https://sitecheck.sucuri.net` / `30` | |

## Companion & Renegade plugins

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_COMPANION_VERSION` | `1.44.1` | Version this Control release expects; drives the fleet rollout breakdown on `/settings/updates`. Leave it unset so the code default tracks each release — a pin in `.env` goes stale. |
| `CLOCKWORK_RENEGADE_VERSION` | `1.2.1` | Same for Renegade. |
| `CLOCKWORK_COMPANION_LOCAL_PATH` / `CLOCKWORK_RENEGADE_LOCAL_PATH` | `~/Projects/clockwork-companion` / `~/Projects/clockwork-renegade` | Local checkout used for deploys during development. Only the release allow-list of files is shipped from it. |
| `CLOCKWORK_COMPANION_DIST_URL` / `_DIST_SHA256` | unset | Signed tarball mode; the sha256 is required when the URL is set. |
| `CLOCKWORK_COMPANION_RELEASE_ZIP_URL` / `CLOCKWORK_RENEGADE_RELEASE_ZIP_URL` | GitHub "latest release" zip | Fallback when no local checkout exists. |
| `CLOCKWORK_COMPANION_RELEASE_ZIP_SHA256` / `CLOCKWORK_RENEGADE_RELEASE_ZIP_SHA256` | unset | Pin a release zip's sha256. Without a pin the zip is checked against the release's published `.sha256` sidecar. |
| `CLOCKWORK_RELEASE_ZIP_REQUIRE_CHECKSUM` | `true` | With neither a pin nor a published sidecar, the release-zip download is refused. Applies to both plugins. |
| `CLOCKWORK_COMPANION_TIMEOUT` / `_TIMEOUT_MULTISITE` | `30` / `60` | Seconds per call; multisite sites boot the whole network per request. Long calls (updates) pass their own timeout. |
| `CLOCKWORK_COMPANION_VERIFY_TLS` | `true` | Validate each site's certificate on Companion/Renegade calls. `false` turns validation off for **every** site. Exempt one broken site with its **Verify TLS certificate** switch instead (admin-only, logged); `clockwork:companion-tls-check` finds them. SSO links and HTTP secret rotation are refused for an exempted site. |

`CLOCKWORK_UNLOCK_HUB_DOMAIN`, listed here before, is not read by Control.

## AiRemedy

| Variable | Default | Notes |
|---|---|---|
| `OPENROUTER_API_KEY` | unset | Cloud LLM used for triage. Can also be stored via Settings. The model is a setting (default `anthropic/claude-sonnet-4.5`), not an env var. Prompts are redacted before they leave — see [Features → AiRemedy](/docs/features/ai-remedy). |
| `CLOCKWORK_AI_REMEDY_DEBOUNCE_SECONDS` | `60` | How long `clockwork:watch-server-spikes` waits before re-measuring an elevated server; triage only starts if the spike is still there. `--no-debounce` skips the wait. |
| `CLOCKWORK_AI_REMEDY_PID_MAX_AGE_MINUTES` | `10` | `kill`/`renice`/`ionice` fixes name PIDs from the diagnosis telemetry; past this age a PID may have been reused, so the fix is refused. |

`CLOCKWORK_LM_STUDIO_BASE_URL` / `_MODEL` / `_API_KEY` / `_TIMEOUT` still exist in `config/clockwork.php`, but **no code reads them** — the local-LLM log analyzer they were meant for was never built. Setting them does nothing.

## Operator identity

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_OPERATOR_NAME` | `Clockwork operator` | Appears in client-facing Slack messages and email footers. |
| `CLOCKWORK_OPERATOR_CONTACT_EMAIL` | unset | Appended to the uptime prober's User-Agent — sent to every monitored site on every probe. |
| `CLOCKWORK_OPERATOR_SUPPORT_URL` / `_WEBSITE_URL` | unset | Linked in client Slack alerts / client email footers. |

## Client reports, domains, SEO

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_REPORTS_TIMEZONE` | `America/New_York` | Zone used for times and uptime periods in client reports. Invalid → UTC. |
| `CLOCKWORK_RDAP_TIMEOUT` / `_RATE_LIMIT` / `_TLD_BACKOFF_HOURS` | `10` / `10` / `2` | Domain-expiration RDAP lookups. |
| `CLOCKWORK_SEO_MONITORING_ENABLED` / `_SEO_ROBOTS_TXT_TIMEOUT` | `true` / `10` | |

## Modules, telemetry, system updates

| Variable | Default | Notes |
|---|---|---|
| `CLOCKWORK_MODULES_API_URL` / `_MODULES_CACHE_TTL` | `https://clockworkcontrol.com/api/modules.json` / `21600` | Module directory feed at `/settings/modules`. |
| `CLOCKWORK_TELEMETRY_ENABLED` | `true` | Weekly anonymous report; disable here or in Settings → Maintenance. |
| `CLOCKWORK_TELEMETRY_ENDPOINT` | `https://telemetry.clockworkcontrol.com/v1/report` | Receives payload `schema_version: 2`. |
| `CLOCKWORK_UPDATE_CHANNEL` | `stable` | Cosmetic label only. |
| `CLOCKWORK_UPDATE_REPO` | `Clockwork-Web-Dev-LLC/clockwork-control` | Present in config but not read by any code — the release check does not build its URL from it. |
| `CLOCKWORK_UPDATES_API_URL` | `https://api.github.com/repos/Clockwork-Web-Dev-LLC/clockwork-control/releases/latest` | The release-check endpoint. Set this (not `CLOCKWORK_UPDATE_REPO`) when running a fork or a mirror. |
| `CLOCKWORK_UPDATES_CACHE_TTL` | `43200` | |
| `CLOCKWORK_ARCJET_BOTS_URL` | arcjet well-known-bots raw URL | Override only if you mirror it. |

The telemetry report contains a random install ID, site and server counts **as ranges**, and the enabled module IDs each with a count range — nothing else (schema version 2 dropped the exact counts). No URLs, credentials, content or IPs. See [Features → System updates](/docs/features/system-updates) for the update settings.
