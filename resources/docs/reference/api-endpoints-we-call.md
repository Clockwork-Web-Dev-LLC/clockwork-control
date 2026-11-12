---
title: APIs we call
section: Reference
order: 10
updated: 2026-11-12
author: Aaron Reimann
tags: [reference, api, integrations]
tracks: [app/Services/*/*Client.php, modules/*/src/*Client.php, app/Services/Companion/ClockworkCompanionClient.php]
---

Every outbound HTTP call this app makes, grouped by service. If something feels mysterious ("where does this number come from?"), the source is almost certainly in this list. Endpoints are the exact paths the corresponding `*Client.php` actually hits — kept synchronized across core services and modules by the `tracks:` glob above.

**Two rules apply to every hosting/cloud client** (Pressable, SpinupWP, Kinsta, Cloudways, WP Engine, GridPane, TurnkeyWP): a 429 is retried for any method, but a 5xx or a dropped connection is retried only for `GET`/`HEAD` — a `POST` that may already have run (create, reboot, rotate) is never sent twice; other 4xx never retry. And every outbound request to a site or a configurable base URL goes through `SsrfGuard`: A and AAAA are resolved separately, the checked addresses are pinned for the connection (no DNS-rebinding swap), private/loopback targets are refused unless `CLOCKWORK_ALLOW_PRIVATE_HOSTS=true`, and API keys and webhook URLs are kept out of logs and stored error messages.


## DigitalOcean — `https://api.digitalocean.com/v2`

`modules/DigitalOcean/src/DigitalOceanClient.php` · Bearer `CLOCKWORK_DIGITALOCEAN_TOKEN`

| Method | Path | What it does |
|---|---|---|
| GET | `/account` | Sanity-check the token (`clockwork:digitalocean-test`). |
| GET | `/droplets` | List every droplet, paginated 200 at a time. Used for IP↔server matching during import. |
| GET | `/monitoring/metrics/droplet/cpu` | Per-droplet CPU jiffy series. |
| GET | `/monitoring/metrics/droplet/load_1` | 1-minute load. |
| GET | `/monitoring/metrics/droplet/memory_{free,total,available}` | Memory series. We use `available`, not `free` — see CLAUDE.md gotcha. |
| GET | `/monitoring/metrics/droplet/filesystem_{free,size}` | Disk series. |

Driven by `clockwork:poll-servers` every 5 minutes for servers whose `provider='digitalocean'`.

## Hetzner Cloud — `https://api.hetzner.cloud/v1`

`modules/Hetzner/src/HetznerClient.php` · Bearer `CLOCKWORK_HETZNER_TOKEN`

| Method | Path | What it does |
|---|---|---|
| GET | `/locations` | Auth probe (Hetzner has no `/account`). Used by `clockwork:hetzner-test` and the inventory bootstrap. |
| GET | `/servers` | List every server in the project, paginated (50/page). Used for IP↔server matching during import. |
| GET | `/servers/{id}/metrics?type=cpu` | Per-server CPU%, ready-to-use percentage (no jiffy delta). |
| GET | `/servers/{id}/metrics?type=disk` | Disk IO rate (not capacity %). |
| GET | `/servers/{id}/metrics?type=network` | Network throughput. |

Driven by `clockwork:poll-servers` every 5 minutes for servers whose `provider='hetzner'`. Hetzner's metrics surface is narrower than DO's — no memory, no filesystem-free, no load. Secondary panels stay null on Hetzner servers.

## Azure — `https://management.azure.com` (ARM) + Azure Monitor Metrics

`modules/Azure/src/AzureClient.php` · OAuth 2.0 client-credentials (Service Principal) against `https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token`, Bearer token cached for its lifetime and shared across client instances.

| Method | Path | What it does |
|---|---|---|
| GET | `/subscriptions/{id}` (`api-version=2022-12-01`) | Auth probe (`clockwork:azure-test`). |
| GET | `/subscriptions/{id}/providers/Microsoft.Compute/virtualMachines` (`api-version=2024-03-01`) | List every VM in the subscription, paginated via `nextLink` (its query string is kept). Used for IP↔server matching during import/reconcile; VMs with the same name are told apart by resource group. |
| GET | `/subscriptions/{id}/providers/Microsoft.Network/publicIPAddresses` (`api-version=2024-03-01`) | Public IPs — Azure doesn't expose them directly on the VM object, so `ReconcileProvider` cross-references NIC linkage to match by `Server::hostname`. |
| GET | `{resourceId}/providers/microsoft.insights/metrics` (`api-version=2018-01-01`) | Per-VM metrics (`Percentage CPU`, `Available Memory Bytes`), 1-minute average interval over a caller-supplied timespan. |

Third cloud provider alongside DigitalOcean and Hetzner — `clockwork:poll-servers` and `clockwork:reconcile-provider` branch on all three. Azure Monitor exposes CPU and memory directly; disk % would need the Azure Monitor Agent installed per-VM, so disk stays null on Azure servers the same way Hetzner's does. See [Integrations → Azure](/docs/integrations/azure).

## Vultr — `https://api.vultr.com/v2`

`modules/Vultr/src/VultrClient.php` · Bearer `CLOCKWORK_VULTR_API_KEY`

| Method | Path | What it does |
|---|---|---|
| GET | `/account` | Auth probe — `/settings/diagnostics` Vultr check. |
| GET | `/instances` | List every instance, cursor-paginated (`meta.links.next`). Used for IP↔server matching during reconcile. |

Driven by `clockwork:reconcile-provider` for IP matching. No metrics endpoint is called — Vultr's API v2 doesn't expose CPU/memory/disk time series, so `VultrCloudProvider::metrics()` always returns nulls and `clockwork:poll-servers` gets no signal for `provider='vultr'` servers beyond alive/dead. See [Integrations → Vultr](/docs/integrations/vultr).

## Linode (Akamai) — `https://api.linode.com/v4`

`modules/Linode/src/LinodeClient.php` · Bearer `CLOCKWORK_LINODE_TOKEN`

| Method | Path | What it does |
|---|---|---|
| GET | `/account` | Auth probe — `/settings/diagnostics` Linode check. |
| GET | `/linode/instances` | List every linode, page-paginated. Used for IP↔server matching during reconcile. |
| GET | `/linode/instances/{id}/stats` | CPU time series (`data.cpu = [[unix_ts, pct], …]`, summed across all vCPUs — `LinodeCloudProvider::metrics()` divides by `server.vcpus` to normalize to a single-core percentage). |

Driven by `clockwork:poll-servers` (CPU only — memory/disk/load stay null, same gap as Hetzner/Azure) and `clockwork:reconcile-provider` for IP matching. See [Integrations → Linode](/docs/integrations/linode).

## DigitalOcean Spaces — S3-compatible

`app/Services/DigitalOcean/SpacesClient.php` · HMAC `CLOCKWORK_DO_SPACES_KEY` + `_SECRET` (NOT the DO PAT)

S3 `ListObjectsV2` against `<bucket>/<domain>/`, using the resolved credentials (Settings first, then `.env`) for every read; a listing failure is reported, not swallowed into "no backups". SpinupWP writes backups as `<domain>/<YYYY-MM-DD-HH-MM-SS>-<suffix>.{sql.gz|tar.gz}`; we group by timestamp into one row per backup run. Used because SpinupWP's REST API exposes backup *config* but not *history*.

## SpinupWP — `https://api.spinupwp.app/v1`

`modules/SpinupWp/src/SpinupWpClient.php` · Bearer `CLOCKWORK_SPINUPWP_TOKEN`

| Method | Path | What it does |
|---|---|---|
| GET | `/servers`, `/servers/{id}` | Inventory bootstrap + per-server refresh. |
| GET | `/sites`, `/sites/{id}` | Same for sites. Includes `backups` sub-object (config only). |
| GET | `/sites/{id}/events` | Recent events; falls back gracefully on older accounts. |

Hourly import at :30 (`clockwork:import-spinupwp`). The client has generic `post`/`put`/`delete` helpers, but nothing in Control calls SpinupWP write endpoints today — the "migration runner" older docs mention was never built.

## Pressable — `https://my.pressable.com/v1`

`modules/Pressable/src/PressableClient.php` · OAuth 2.0 client-credentials against `https://my.pressable.com/auth/token`, Bearer token cached ~55 of its 60-minute life. No server concept — every call is addressed by `site_id` alone. The account-wide bearer token is only ever sent to the Pressable API host.

| Method | Path | What it does |
|---|---|---|
| GET | `/account` | Auth probe (`clockwork:pressable-test`). |
| GET | `/sites` | Inventory bootstrap (paginated). |
| GET | `/sites/{id}` | Per-site refresh. |
| DELETE | `/sites/{id}/edge-cache`, `/sites/{id}/object-cache` | Cache-flush buttons on the site detail page. |
| POST | `/sites/{id}/wordpress/commands`, `/sites/{id}/wordpress/wpcli` | Fire-and-forget shell / wp-cli commands — see `PressableCommandRunner` for how this becomes synchronous (result read back from the activity log, not the response body). |
| GET | `/sites/{id}/backups`, `/backups/fs`, `/backups/db` | Backup run history — `clockwork:pressable-backups-report` (06:32 daily). |
| GET | `/sites/{id}/reports/performance/latest` | Pressable's own Lighthouse report — see [Integrations → Pressable](/docs/integrations/pressable). |
| GET | `/sites/{id}/statistics` | Page-view stats — `clockwork:pressable-traffic-report` (04:45 daily). |
| GET | `/sites/{id}/security-alerts/{plugins,themes}` | Known-vulnerability + Defensive Mode status — `clockwork:pressable-security-summary-report` (06:39 daily), Pressable-only, no SpinupWP equivalent. |
| POST | `/sites/{id}/metrics`, `/sites/{id}/logs/activity` | CPU/MySQL resource metrics and the activity-log poll `PressableCommandRunner` uses for command results. |

## Cloudflare — `https://api.cloudflare.com/client/v4`

`app/Services/Cloudflare/CloudflareClient.php`

- `CLOCKWORK_CLOUDFLARE_API_TOKEN` — every read, plus the custom-WAF and redirect-rule writes (scopes in [Integrations → Cloudflare](/docs/integrations/cloudflare)).
- `CLOCKWORK_CLOUDFLARE_WRITE_TOKEN` — optional; the client uses it for rate-limiting rule writes, cache purges and DNS record edits. Without it those calls fail with a clear error.

| Method | Path | What it does |
|---|---|---|
| GET | `/zones?name=...` | Zone lookup by hostname. |
| GET | `/zones/{id}/rulesets/phases/{phase}/entrypoint` | Redirect / Transform / WAF / Config rules. |
| GET | `/zones/{id}/pagerules` | Legacy Page Rules. |
| GET | `/zones/{id}/dns_records` | DNS table for the diagnostic dump. |
| PUT | `/zones/{id}/rulesets/phases/http_request_firewall_custom/entrypoint`, `…/http_request_dynamic_redirect/entrypoint` | Custom WAF / redirect rules (`putCustomFirewallRules`, `putRedirectRules`). |
| GET/PUT/DELETE | `/zones/{id}/rulesets/phases/http_ratelimit/entrypoint[/rules/{id}]` | Rate-limiting rules — `clockwork:cf-rate-limit`. Write token. |
| POST | `/zones/{id}/purge_cache` | URL purge after updates / the site cache-flush button. Write token. |
| PATCH | `/zones/{id}/dns_records/{id}` | `updateDnsRecord()` exists (write token) but nothing in Control calls it. |

## Bill.com — `https://api.bill.com/api/v2`

`modules/BillCom/src/BillComClient.php` · Session-based: POST `/Login.json` with username/password/orgId/devKey, cache `sessionId` for 25 min. The advertised v3 hostname has no DNS — v2 is what works.

`POST /List/{Customer,Item,Invoice}.json` (paginated 100 at a time, date-filtered for invoices).

Daily at 01:00 + 01:30, gated on the Bill.com enabled switch (Settings first, then `CLOCKWORK_BILL_COM_ENABLED`).

## Companion plugin — `https://{domain}/wp-json/clockwork/v1/*` (or `clockwork-renegade/v1/*`)

`app/Services/Companion/ClockworkCompanionClient.php` · HMAC-SHA256 with per-site secret (`X-Clockwork-Signature` + `X-Clockwork-Timestamp`, 5-min replay window), or 256-bit cryptographic connection key for Clockwork Renegade. Dynamically selects route namespace (`clockwork/v1` vs `clockwork-renegade/v1`).

Transport rules (November 2026):

- **TLS is verified** on every call (`CLOCKWORK_COMPANION_VERIFY_TLS`, default on). A site with a broken chain can be exempted with its per-site switch; SSO links and HTTP secret rotation are refused while it is.
- **Mutating requests are sent once.** A 2xx that isn't labelled JSON is parsed for JSON before anything else; the `?rest_route=` fallback only fires for an HTML page and never for `/secret/rotate`. Only `GET`s are retried after an HTTP error or timeout (other methods only when the name didn't resolve or the connection was refused), and a retry is re-signed with fresh headers.
- **SSO links** returned by the site are validated and rebuilt — backslashes, userinfo and unknown hosts are refused, never followed as returned.
- **Secret rotation** is two-phase: the new secret must be 64 hex characters and is confirmed with the site before Control switches to it.

Routes:
- Diagnostics & Discovery: `/health`, `/detect`, `/snapshot`, `/environment` (PHP, MySQL, and WP runtime telemetry), `/debug-log` (inspector, `lines` param) + `POST /debug-log/clear`.
- Inventory & Admin: `/plugins`, `/admins`, `/wp-cron`, `/comments-summary`, `/lockouts`, `/wordfence-blocks`.
- Plugin Lifecycle: `POST /plugins/toggle` (activate/deactivate), `POST /plugins/delete`, `POST /plugins/install` (by slug or signed package URL).
- Updates: `POST /updates/plugin`, `POST /updates/theme`, `POST /updates/core`, `POST /updates/translations`.
- Database Maintenance: `/database/summary`, `POST /database/optimize` (table optimization and cleanup).
- Backups & Restores: `POST /backups-report`, `POST /backup/create` (direct-to-S3 Glacier streaming backup; Companion rejects non-public `upload_url` values before dumping), `POST /backup/restore/stage`, `GET /backup/restore/status`, `POST /backup/restore/apply` (two-step off-site Glacier restore; stage download URLs must be public HTTPS with no redirects).
- Contact Forms & SSO: `/form-subscriptions`, `POST /test-contact-form`, `POST /sso/link`.

Full details on the `architecture/companion-plugin` page. Control only mints restore/download URLs for keys that `BackupArchiveEnumerator::belongsToSite()` accepts.

## Kinsta — `https://api.kinsta.com/v2`

`modules/Kinsta/src/KinstaClient.php` · Bearer `CLOCKWORK_KINSTA_API_KEY`.

| Method | Path | What it does |
|---|---|---|
| GET | `/sites`, `/sites/{id}/environments`, `/sites/environments/{id}[/domains\|/backups]` | Inventory, domains and backup history. |
| GET | `/company/{id}/user` | Connection test. Only a 2xx (or the 400/422 a valid key gets) passes — 403/429/5xx no longer read as "working". |
| POST | `/sites/environments/{id}/restore/{backupId}` | Restore a Kinsta backup. |
| POST | `/sites/environments/{id}/ssh/set-status`, `…/ssh/generate-password`, `…/ssh/set-allowed-ips` | SSH access for command execution and Companion installs. A generated password is kept per environment and regenerated only when it stops working. |

## WP Engine — `https://api.wpengine.com/v1`

`modules/WPEngine/src/WPEngineClient.php` · Basic Auth (`CLOCKWORK_WPENGINE_API_USER_ID` / `_API_PASSWORD`).

| Method | Path | What it does |
|---|---|---|
| GET | `/installs`, `/installs/{name}[/domains\|/backups\|/ssl_certificates]` | Inventory, domains, backups, certificates. |
| POST | `/installs/{name}/ssl_certificates`, `/ssh_keys` | Certificate request; register Control's SSH key for the SSH gateway. |

## Cloudways — `https://api.cloudways.com/api/v2`

`modules/Cloudways/src/CloudwaysClient.php` · `POST /oauth/access_token` with email + API key; the bearer token is shared across client instances.

| Method | Path | What it does |
|---|---|---|
| GET | `/server`, `/server/{id}`, `/app/{id}` | Inventory. |
| GET | `/server/monitorSummary`, `/server/diskUsage` | Metrics (Cloudways is also a `CloudProvider`). |
| POST | `/app/manage/takeBackup`, `/app/manage/restoreBackup` | Backups. |
| GET/POST | `/ssl_certificate/{appId}`, `/ssl_certificate/install/letsEncrypt` | Certificates. |

## GridPane — `https://my.gridpane.com/oauth/api/v1`

`modules/GridPane/src/GridPaneClient.php` · Bearer `GRIDPANE_API_KEY`. The base URL must be `https://` and pass the SSRF guard, so a mistyped or hostile value can't send the key in clear text or to an internal address.

| Method | Path | What it does |
|---|---|---|
| GET | `/user` | Connection test (`clockwork:test-gridpane`). |
| GET | `/server`, `/server/{id}`, `/site`, `/site/{id}` | Inventory for `clockwork:import-gridpane` (paginated). |
| GET | `/backups/schedules/site/{id}` | Backup schedule. |
| PUT | `/site/run-wp-cli/{id}` | Remote wp-cli (blocked in view-only mode). |

## TurnkeyWP — `https://app.turnkeywp.com/api/v1`

`modules/TurnkeyWp/src/TurnkeyWpClient.php` · Bearer `TURNKEYWP_TOKEN`. Full reference: [TurnkeyWP API](/docs/integrations/turnkeywp-api).

| Method | Path | What it does |
|---|---|---|
| GET | `/user`, `/servers[/{id}]`, `/sites[/{id}]` | Connection test + inventory (paginated). |
| GET | `/sites/{id}/events`, `/events/{id}`, `/sites/{id}/traffic`, `/servers/{id}/traffic` | Events and traffic. |
| POST | `/sites/{id}/purge-cache`, `/servers/{id}/reboot`, `/servers/{id}/services/{service}/restart`, `/servers/{id}/ssh-keys` | Actions (blocked in view-only mode). |

## Chrome UX Report — `https://chromeuxreport.googleapis.com/v1/records:queryRecord`

`modules/PageSpeedInsights/src/ChromeUxReportClient.php` · Same Google API key as PSI. 28-day real-user Core Web Vitals per origin — `clockwork:collect-field-metrics` (weekly).

## Pressable Lighthouse

`modules/Pressable/src/PressableLighthouseClient.php` wraps Pressable's own `/sites/{id}/reports/performance/latest` (listed under Pressable above) as a performance-scan result. No separate host.

## Module directory — `https://clockworkcontrol.com/api/modules.json`

`modules/Core/src/ModuleDirectoryClient.php` · Plain GET of the module catalog (`CLOCKWORK_MODULES_API_URL`), cached `CLOCKWORK_MODULES_CACHE_TTL` seconds. Shown at `/settings/modules`.

## Sucuri SiteCheck client location

Both `app/Services/Security/SucuriSiteCheckClient.php` and `modules/Sucuri/src/SucuriSiteCheckClient.php` exist. `IntegrationServiceProvider` aliases the app class name to the module's client, so `clockwork:scan-sitecheck` actually runs `Modules\Sucuri\SucuriSiteCheckClient`. Disabling the Sucuri module (or GTmetrix / PSI) now really stops its scans.

## wpvulnerability.net — `https://www.wpvulnerability.net/plugin/{slug}`

`app/Services/Security/WpVulnerabilityClient.php` · No auth, keyless. `GET` per unique plugin slug installed anywhere in the fleet (~150-250 slugs), 100ms between requests, replaces the local `plugin_vulnerabilities` mirror in one transaction. Per-slug failures are recorded but don't abort the run, and a failed slug keeps its earlier entries. Each slug's last successful lookup is kept in the `plugin_vulnerabilities.last_lookups` setting, so client reports can tell a plugin that was never looked up from one with nothing found. Replaced Wordfence's free Threat Intelligence v2 feed after it moved to authenticated v3 — wpvulnerability.net aggregates CVE/Patchstack/WPScan/Wordfence into one free feed. Feeds the Issues page's vulnerable-plugin flags. Daily at 03:15 (`clockwork:refresh-plugin-vulnerabilities`). Separate from Pressable's own CVE feed (`security-alerts/plugins`/`themes` on `PressableClient`) — Pressable-hosted sites get both. Each advisory's `operator` block becomes the stored range: `lt`/`lte` set the upper bound, `gt`/`gte` the lower bound (the operator decides the side, whichever slot it arrives in), and `eq` an exact release (`from_version = to_version`, both inclusive). `patched_in` is only set for an `lt` bound on a fixed advisory.

## WordPress.org Plugin Information — `https://api.wordpress.org/plugins/info/1.2/`

`app/Services/Security/PluginDirectoryClient.php` · No auth, keyless. `GET ?action=plugin_information&request[slug]={slug}` with `User-Agent: Clockwork-Monitoring/1.0 (+plugin-directory-check)`. 100ms delay between requests. Queries unique plugin slugs across the fleet to detect closed/abandoned zombieware plugins (`plugin_directory_statuses`). Tolerates partial failures; non-closed/not_found responses for premium plugins never alert. Weekly on Mondays at 03:30 UTC (`clockwork:refresh-closed-plugins`).

## WordPress.org Theme Information — `https://api.wordpress.org/themes/info/1.2/`

`app/Services/Updates/ThemeIdentityGuard.php` · No auth, keyless. `GET ?action=theme_information&request[slug]={slug}` with `User-Agent: Clockwork-Monitoring/1.0 (+theme-identity-check)`, 8s timeout, retried twice on connection errors and 5xx. Called by the nightly update loop (`clockwork:run-nightly-plugin-updates`) once per theme folder that has an update pending, to check the installed theme is the directory theme on offer (see Features → Updates, *Theme slug collisions*). An error body (`{"error": "Theme not found"}`, usually HTTP 404) means the folder isn't listed; a failed lookup falls back to the snapshot checks and never stops the night.

## CISA Known Exploited Vulnerabilities (KEV) — `https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json`

`app/Services/Security/CisaKevClient.php` · No auth, keyless official JSON feed (~1.7k active in-the-wild exploitation entries). Single daily download at 03:20 UTC (`clockwork:refresh-cisa-kev`), atomic swap (`cisa_kev_entries`) via database transaction and chunked insert. Used at query-time to badge CVEs detected in installed plugins as `Actively exploited (CISA KEV)`.

## endoflife.date — `https://endoflife.date/api/v1/products/{product}`

`app/Services/Runtime/EndOfLifeClient.php` · No auth, keyless v1 JSON API. Daily sync at 05:10 UTC (`clockwork:refresh-runtime-eol`) for products `/php` and `/wordpress`. Stores parsed release cycles in `app_settings` for the Capacity dashboard (`/capacity`) and per-site tech stack widgets without blocking on HTTP at request time.

## Sucuri SiteCheck — `https://sitecheck.sucuri.net/api/v3/?scan=<url>`

No auth, ~30 req/min ceiling — `clockwork:scan-sitecheck` sleeps 250 ms between sites. Same engine ManageWP resold. Weekly Monday 02:00.

## GTmetrix REST v2 — `https://gtmetrix.com/api/2.0`

`modules/GTmetrix/src/GtmetrixClient.php` · HTTP Basic, API key as username, blank password. **Primary performance engine.** `POST /tests` (JSON:API — `Content-Type: application/vnd.api+json` is mandatory; `location` is an integer ID, not a slug) then poll `GET /tests/{id}` at 5s intervals, 180s ceiling. Completion = `data.type` flips to `report` (the `state` attribute disappears). A permanent HTTP error (e.g. 4xx other than 429) stops polling at once instead of burning the whole ceiling. Nightly 04:45 weekly-rotation run.

## Google PageSpeed Insights v5 — `https://www.googleapis.com/pagespeedonline/v5/runPagespeed`

`modules/PageSpeedInsights/src/PageSpeedInsightsClient.php` · `key=CLOCKWORK_PSI_API_KEY` (free 25k/day). **Fallback engine** — called when GTmetrix encounters an error or reaches capacity; rows tagged `engine='psi-fallback'`. One request asks for four Lighthouse categories via repeating `category=` params (`performance`, `accessibility`, `best-practices`, `seo`). Bracket arrays (`category[0]=`) are ignored by PSI v5.

## DataForSEO v3 — `https://api.dataforseo.com` (SEO module)

`modules/Seo/src/DataForSeo/DataForSeoClient.php` · HTTP basic auth with the API login and password. Every request is a JSON array of task objects; every response carries `status_code`, `cost` and a `tasks` array. Each paid call passes `BudgetGuard` first and is written to `seo_api_usage` with the cost DataForSEO reported. Refusals (401, 402 out of funds, 429) are never retried. `CLOCKWORK_SEO_DATAFORSEO_SANDBOX=true` swaps the host for `sandbox.dataforseo.com`.

- `GET /v3/appendix/user_data` — free; the Test button and balance.
- `POST /v3/dataforseo_labs/google/keyword_overview/live` — up to 700 keywords per call: volume, CPC, competition, difficulty and intent in one answer.
- `POST /v3/keywords_data/google_ads/search_volume/live` — up to 1,000 keywords per call: city-level volume, only when a site has a market city.

## Google Cloud Web Risk — `https://webrisk.googleapis.com/v1/uris:search`

`GET` with `uri=` and repeating `threatTypes=`; the key (`CLOCKWORK_GOOGLE_WEB_RISK_KEY`) goes in the `X-goog-api-key` header. Primary source for `clockwork:check-blacklists`. Empty JSON `{}` means clean.

## Google Safe Browsing v4 — `https://safebrowsing.googleapis.com/v4/threatMatches:find`

`POST`; the key (`CLOCKWORK_GOOGLE_SAFE_BROWSING_KEY`) goes in the `X-goog-api-key` header. Used only when `CLOCKWORK_GOOGLE_WEB_RISK_KEY` is empty. The v4 secret must not be copied into the Web Risk env var — they are different APIs, and stuffing a v4 key into the Web Risk slot would call `webrisk.googleapis.com` with a key that API will reject.

## URLhaus — `https://urlhaus-api.abuse.ch/v1/host/`

`POST`, `Auth-Key: CLOCKWORK_URLHAUS_AUTH_KEY` (free registration, optional).

## Spamhaus DBL — DNS, no API

`{domain}.dbl.spamhaus.org` lookup. 127.0.1.x return codes mean spam (2), phish (4), malware (5), botnet (6). Always runs, no key needed.

## Twilio — SMS, via the official PHP SDK (`twilio/sdk`)

`modules/Twilio/src/TwilioClient.php` · Auth is Account SID + Auth Token (`TWILIO_ACCOUNT_SID`/`TWILIO_AUTH_TOKEN`), no raw `Http::` calls — the SDK's `Client::messages->create()` handles the actual `api.twilio.com` request. Sends one SMS per on-call recipient for care-plan site-down/site-up alerts (`App\Services\Twilio\SmsNotifier`), mirroring `MattermostNotifier`'s public surface so `UptimeStateUpdater` can fire both channels with parallel signatures. Gated on `TWILIO_ENABLED` — kept `false` pre-A2P-10DLC-approval to preserve Mattermost-only behavior even with credentials present. Zero on-call recipients falls back to email + a Mattermost `@channel` warning so an alert is never silently dropped. See [Integrations → Twilio](/docs/integrations/twilio).

## OpenRouter — `https://openrouter.ai/api/v1/chat/completions`

`modules/AiRemedy/src/Services/OpenRouterClient.php` · Bearer `OPENROUTER_API_KEY`. AiRemedy triage: server telemetry (load, top processes, recent log lines) goes out after redaction of credential-looking strings, wrapped in a random per-request delimiter so text from the server can't pose as instructions. See [Features → AiRemedy](/docs/features/ai-remedy).

## Slack — webhook `CLOCKWORK_SLACK_WEBHOOK_URL`

`modules/Slack/src/SlackNotifier.php` · `POST` JSON to an incoming-webhook URL, or a Slack workflow/trigger webhook URL. Site-supplied text has mentions, links and code fences neutralised before it's posted. One failing chat channel doesn't stop the others.

## Mattermost — webhook `CLOCKWORK_MATTERMOST_WEBHOOK_URL`

`modules/Mattermost/src/MattermostNotifier.php` · `POST {text, channel?, username, icon_emoji, attachments?}`. Channel slug must be lowercase — Mattermost silently rejects mixed case.

## Google OAuth — `accounts.google.com` + `oauth2.googleapis.com`

Via `laravel/socialite` Google driver. Authorize → token → userinfo. `GOOGLE_HD` optionally pins to a Workspace domain.

## Google Search Console API — `https://searchconsole.googleapis.com/webmasters/v3`

`modules/Seo/src/Google/SearchConsoleClient.php`, on the SEO module's agency OAuth connection (`webmasters.readonly`). `GET /sites` lists the properties the connection can see; `POST /sites/{siteUrl}/searchAnalytics/query` with the URL-encoded property (`https://www.example.com/` or `sc-domain:example.com`). Daily `date` totals, plus `page`, `query` and `page,query` rows per calendar month, paged 25,000 rows with `startRow`, at most one call a second. Quotas: 1,200 queries/min per site and per user, plus a load quota. A 429, or a 403 `quotaExceeded`/`rateLimitExceeded`, is never resent: the site stops for the night. Days are Pacific Time; 16 months retention.

## Google Analytics Data API — `https://analyticsdata.googleapis.com/v1beta`

`modules/Seo/src/Google/AnalyticsDataClient.php`, same connection (`analytics.readonly`). `POST /properties/{id}:batchRunReports` with `returnPropertyQuota: true`: daily channel and AI-source rows for charts, and calendar-month reports (no `date` dimension) for every month figure. The sync stops a property below 1,000 hourly tokens (200,000/day and 40,000/hour per property).

## Google OAuth (SEO data connection) — `accounts.google.com` + `oauth2.googleapis.com`

`modules/Seo/src/Google/GoogleOAuth.php`, plain `Http`, separate from login. Consent with `access_type=offline`, `prompt=consent`; code exchange and refresh at `oauth2.googleapis.com/token`; `openidconnect.googleapis.com/v1/userinfo` for the connected email; `oauth2.googleapis.com/revoke` on disconnect. `invalid_grant` marks the connection revoked and sends one chat alert.

## Mailgun — `MAILGUN_ENDPOINT` (api.mailgun.net | api.eu.mailgun.net)

Symfony Mailgun transport. Only active when `MAIL_MAILER=mailgun`. Sends contact-form failure / recovery alerts and the monthly summaries.

## Arcjet — `https://raw.githubusercontent.com/arcjet/well-known-bots/main/well-known-bots.json`

Plain GET, no auth. Refreshed daily at 03:00 into `allowed_bots`.

## ICANN RDAP — `https://rdap.org`

`app/Services/Domains/RdapClient.php` (`RdapClient`) · Public ICANN Registration Data Access Protocol (RFC 7483 / 9083), no authentication key required.

| Method | Path | What it does |
|---|---|---|
| GET | `/domain/{domain}` | Resolves domain registration, registrar vCard, and expiration timestamp. Follows 302 redirects to authoritative TLD registries (e.g. Verisign, PIR). |

Driven by `clockwork:check-domain-expirations` daily at 06:05 UTC. Rate-limited to 10 requests per 10 seconds, with automated 2-hour backoff upon HTTP 429/503 responses from specific TLD endpoints. See [Features → Domain expiration tracking](/docs/features/domain-expiration).

## LM Studio — not called

`config/clockwork.php` still has an `lm_studio` block, but no code makes requests to it: the nginx-log threat analyzer it was meant for was never built.

## Out-of-process: SSH

Not HTTP, but worth listing here because it is by far the highest-volume external dependency. Every server we manage is reached via `phpseclib3` (`app/Services/Ssh/SshClient.php`) as each server's own `ssh_user` (pre-filled from `CLOCKWORK_DEFAULT_SSH_USER`, empty by default). Host keys are pinned on first connection and a changed key is refused until `clockwork:ssh-accept-host-key`. The sudo password goes to `sudo -S` on stdin, never on the remote command line; site MySQL credentials (`SiteMySqlClient`), the Companion secret and Control's own DB password stay off command lines too, and wp-config.php is read and written only as the site user. fail2ban commands go through `Fail2banClient`. See [Integrations → SSH and fail2ban](/docs/integrations/ssh-and-fail2ban).
