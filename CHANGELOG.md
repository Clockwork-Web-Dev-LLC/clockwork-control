# Changelog

All notable changes to Clockwork Control will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed
- **SEO opens on its clients.** The gear-menu **SEO** link and `/seo` now land on **SEO → Clients**; the section's tabs are Clients and Settings. The fleet-wide indexability list moved to **Monitoring → Search indexability** (`/monitoring/indexability`) with the same totals and rows, and the Issues page's SEO section links to it. `/seo` redirects, so bookmarks keep working.
- **SEO clients list says what is wrong and what to do.** Each status pill has its reason under it (the sync error, or what a profile is missing), a Setup column shows which of Search Console property, GA4 ID, brand terms and competitors are set, and a client whose own site blocks search engines gets a red pill. A missing or revoked Google connection is one banner above the table, with rows reading "Waiting for Google connection" instead of "Sync error". Clients needing attention sort first, then by clicks. The row opens the client; the five buttons became a "⋯" menu. The name under the domain is the organisation, never a contact person.
- **SEO settings explain a broken Google connection.** The connection card shows Not connected, Connected as the account, Revoked or Error, and keeps the reason for a failed connect (`redirect_uri_mismatch`, `access_denied`, a rejected client, an API that isn't enabled, a missing refresh token) with the fix in plain words until a connect works. The "Falling back to the Google login client" line is replaced by a Google Cloud checklist: which OAuth client is in use, the redirect URI with a copy button, and links to the two APIs to enable. The page has an in-page section nav, and the DataForSEO-only sections are folded away until a DataForSEO login is saved.
- **SEO client pages are grouped and share a header.** The ten equal tabs are now six groups (Overview, Visibility, Content, Research, Technical, Settings) with a second row for a group's pages; every address is unchanged. Each client page starts with the domain, organisation, status and reason, last sync and a Sync now button. Pages that need DataForSEO show a priced "not set up yet" note with a link to Settings instead of a warning.
- **SEO client Overview.** The plain "Numbers" table is now an overview: tiles for clicks, impressions, CTR, average position, non-branded clicks, organic sessions and key events with the change from the month before and from last year (and "not comparable" / "provisional" exactly as the numbers themselves say), a 90-day chart of daily clicks and impressions with annotations and outages marked, the top ten pages and queries, and the biggest drops. The full table stays, folded away, for report copy-paste. It reads stored data only.
- **SEO Add client form.** The client field is a type-to-search picker with organisations first, A to Z. The Search Console field says "Connect Google first; you can pick the property later on the Profile tab" when Google isn't connected, instead of an empty list. The GA4 field accepts a pasted GA4 address or `properties/123456789`. Brand terms are suggested from the domain. **Add several at once** takes pasted `domain, GA4 ID, brand terms` lines (up to 50) and lists what happened to each.
- **SEO priced buttons read the same everywhere.** Every button that spends on DataForSEO (Rankings, Keywords, Research, Backlinks, Site audit, AI visibility) shows its price in the label ("≈ $0.04", "up to $0.075", "≈ $0.0065 a keyword a month") and what is left of the feature cap, the overall cap and the personal allowance on hover. Free actions (keyword Look up, keyword map **Fill figures**, page Audit) are marked Free. Display only: prices, caps and what gets refused are unchanged.
- **SEO empty states have one clear next action.** Rankings, AI visibility, the keyword map, Site audit, Keywords, Page audit, Research and Backlinks each say what is missing and offer a single button for the next step (add tracked keywords, add prompts, import a keyword map, run the first crawl, and so on). Paid first steps are priced buttons that still confirm before spending; nothing runs by itself.
- **SEO Getting started checklist gets out of the way.** It is hidden once the required steps are done, a **Setup** link in the Clients page header reopens it (and says how many optional steps are left), and it returns by itself if a required step comes undone.
- **SEO data blocks show their dates and freshness.** Each block on a client's pages carries a line such as "Search Console through Nov 30 · synced 2 h ago": Search Console and GA4 on the Overview, the last rank check, AI answers, crawl, research counts, backlink totals and keyword map. A Google sync older than 48 hours is shown in amber; nothing shows a date for something that has not happened.
- **SEO pages on a phone.** Tables scroll sideways inside their card instead of widening the page (the Clients list used to push the whole page sideways at 375 px), a client's tab groups wrap into two tidy rows of three, and the Getting started steps and the "needs DataForSEO" note stack cleanly.

## [1.13.0] - 2026-12-01

### Upgrade notes
Do these in order when deploying this release:

1. **Run migrations** (`php artisan migrate --force`). New columns: per-site Companion TLS switch, SSH host-key pins, core-checksum allowlist hashes, `servers.gridpane_server_id`, `servers.provider_state`, `sites.login_protection_lost_at`, client-report `recipients_changed_at` / review reason; backfills for ban jail expiry and report ownership; weekly client-report schedules are converted to monthly; stored code-snippet previews are deleted from the action log.
2. **Check Companion TLS**: `php artisan clockwork:companion-tls-check`. Certificate verification is now on by default, so a site with a broken certificate chain stops answering Companion calls until the chain is fixed or the site is exempted (`--disable-failing`, or the site's **Verify TLS certificate** switch). SSO links and HTTP secret rotation are refused for exempted sites.
3. **Remove leftover wp-config backups**: `php artisan clockwork:remove-wp-config-backups` (dry run), then again with `--delete`. Older versions left world-readable `wp-config.php.clockwork-bak` copies in docroots.
4. **Move screenshots to private storage**: `php artisan clockwork:migrate-site-screenshots` (dry run), then with `--apply`.
5. **Expect one forced logout**: `SESSION_ENCRYPT` now defaults to `true`. If your `.env` does not set it, every user is signed out once on deploy.
6. **SSH host keys are pinned on first connection** after deploy. A rebuilt or re-keyed server then refuses to connect until you run `php artisan clockwork:ssh-accept-host-key {server-id}`, which shows the pinned and presented fingerprints (pass `--fingerprint=SHA256:...` that you verified on the server's console when running non-interactively).
7. **`/dev-login`** now also needs `CLOCKWORK_DEV_LOGIN_ENABLED=true` (plus `APP_ENV=local` and a loopback request).
8. **Review the AiRemedy tier matrix**: process kills and web-service restarts now default to Tier 2 (approval required), but an install that ever saved AiRemedy settings has the old map stored (kill/restart = Tier 1), and a stored rule still wins.
9. **Gatekeeper unlock link**: the hard-coded default unlock URL is gone. Set `CLOCKWORK_GATEKEEPER_UNLOCK_URL` (or the URL on the Gatekeeper settings page / per site), or lockout pages show no unlock link.
10. **Release-zip checksums**: Companion and Renegade release-zip deploys fail closed without a checksum (`CLOCKWORK_RELEASE_ZIP_REQUIRE_CHECKSUM`, default `true`). Pin `CLOCKWORK_COMPANION_RELEASE_ZIP_SHA256` / `CLOCKWORK_RENEGADE_RELEASE_ZIP_SHA256`, or rely on the release's published `.sha256`.
11. **Telemetry receiver**: it must accept payload `schema_version` 2 (ranges instead of exact counts).
12. **Remove the stale Companion pin**: older `.env.example` copies set `CLOCKWORK_COMPANION_VERSION=1.37.1`. Delete that line from `.env` unless you mean to hold the fleet on an old release; the default now comes from `config/clockwork.php`.
13. **Set `CLOCKWORK_CONTROL_EGRESS_IPS`** to Control's public egress address(es) so no site-reported lockout can ever get Control banned.
14. **Live acceptance test before fleet use**: the SSH layer now sends the sudo password on stdin and pins host keys, and this was verified only against a fake SSH connection. On one real server, run one server OS update, one wp-config read (e.g. a site refresh that reads DB credentials) and one fail2ban provision before letting the nightly jobs touch the fleet.
15. New `seo_*` tables (`php artisan migrate`). The same run drops the unused `semrush_domain` column from `seo_site_profiles`. Nothing syncs until a Google OAuth client is entered on **Settings → Integrations → SEO** and an admin connects Google on **SEO → Settings**; setup steps are in the SEO feature doc.

### Security
- **Exploit Shield**: unban, re-ban (toggle) and the retroactive scan are admin-only, like the other ban actions, and their controls are hidden from operators.
- **Google Web Risk and Safe Browsing**: the API key is sent in the `X-goog-api-key` header instead of the URL, so a stored connection error can no longer contain it.
- **Kinsta**: the environment's SSH password is regenerated only when Kinsta rejects it — not on a timeout or network error — and concurrent jobs share one new password.
- **AiRemedy**: a fix command that times out fails the run (its exit status is unknown) instead of being read as a success; the SSH session timeout is restored after sudo commands.
- **Companion installs**: Kinsta and WP Engine send the Companion secret on stdin instead of the command line, and every installer clears any pending rotation secret when it writes the secret.
- **Companion channel**
  - **TLS verification is on by default**: `CLOCKWORK_COMPANION_VERIFY_TLS` now defaults to `true` (1.12.4 introduced the setting but left it `false`, so every Companion call still skipped certificate validation). Each site gains a **Verify TLS certificate** switch (`sites.companion_tls_verify`, admin-only, logged) so one origin with an incomplete certificate chain can be exempted without turning validation off for the fleet. While a site is exempt, SSO login links and HTTP secret rotation are refused for it, because those responses carry credentials over a connection that cannot be authenticated. New `clockwork:companion-tls-check` (`--site`, `--disable-failing`, `--enable-passing`) lists the sites that would fail validation.
  - SSO links returned by a site are validated and rebuilt rather than followed as returned (backslashes, userinfo and unknown hosts are refused); the wp-admin update fallback only signs in as an agency administrator.
  - Mutating requests are sent once: no resend after a non-JSON 2xx, no retry after a timeout or HTTP error; retries are re-signed correctly.
  - Secret rotation is two-phase: a rotated secret must be 64 hex characters and is confirmed with the site before Control switches to it; rotation goes through the same per-site install guards and is logged. Pressable installs reconcile a timed-out bootstrap-secret write and retire the bootstrap secret.
  - Deploys from a local checkout ship only the release allow-list; release zips are verified against a pinned or published sha256 before they reach any site.
- **SSH layer**: host keys are pinned on first connection, and a changed key is refused until accepted with `clockwork:ssh-accept-host-key {server}` (`--fingerprint`, `--forget`; logged). The sudo password, site MySQL credentials, the Companion secret and Control's own database password are never put on a command line. `wp-config.php` is read and written only as the site user, with symlink containment and no `.clockwork-bak` left behind. The fail2ban sudoers grant is narrowed on already-provisioned servers too. The database backup download runs `mysqldump` without a shell, with the password only in the child process's environment.
- **Admin/operator boundary**: every route that changes fleet or server configuration, credentials, recipients or integrations, deletes records, or runs root-level actions is now admin-only, and operators no longer see controls they cannot use.
- **Web layer**
  - Baseline security headers on every web response (`nosniff`, `strict-origin-when-cross-origin`, `X-Frame-Options: SAMEORIGIN` plus CSP `frame-ancestors 'self'`, a restrictive `Permissions-Policy`, HSTS on HTTPS, no `X-Powered-By`).
  - Site screenshots are private and served through the authenticated `GET /sites/{site}/screenshot` route (`clockwork:migrate-site-screenshots --apply` moves existing ones).
  - Sessions are encrypted by default (`SESSION_ENCRYPT=true`); secrets are no longer flashed into the session or echoed back into forms, and the SSH password is never rendered.
  - Login answers with one generic failure message and takes constant time for unknown emails.
  - `confirm()` dialogs are built safely, so names containing quotes cannot break out.
  - Malformed input gets validation errors instead of 500s.
  - `/dev-login` needs `CLOCKWORK_DEV_LOGIN_ENABLED=true`.
  - Re-submitting Add User for an address that already has an active account no longer overwrites its name, password or role (it used to silently demote admins); only a revoked account is restored.
- **Installer**: with an environment that is already configured but a database that cannot be reached, the installer fails closed (503) instead of opening unauthenticated; it no longer echoes stored secrets, keeps existing secrets when a field is left blank, and requires PHP 8.4.
- **Outbound requests (SSRF guard)**: A and AAAA records are resolved separately, checked addresses are pinned for the connection (no DNS rebinding), DNS64 is handled, and the certificate and canary probes are guarded too. Uptime probes cap homepage bodies at 2 MB and pin their connections.
- **Secrets in logs**: Google API keys and chat webhook URLs are kept out of logs and stored error messages; `.env` is written atomically under one lock.
- **Backups**: archive listings no longer hand out presigned S3 links (they returned a 24-hour URL for every archive to any signed-in user, bypassing the admin-only, audited download route added in 1.12.4). Listings link to that route, and only for admins; manifest presigned links are dropped too.
- **Security scans**: the core checksum scan no longer discards findings whose path contains `..` (1.12.4 dropped them, so a planted `wp-includes/shell..php` was never recorded); the file viewer accepts ordinary filenames containing `..` but still refuses `..` path segments, and accepts dotted site users. WordPress 7 exemptions apply only on 7.0+ and only to the file shapes core ships; allowlisted core files are pinned to their content hash and flagged again when they change.
- **Ban pipeline**: the fail2ban jail expiry is recorded on every ban, so a returning attacker is banned again; repeat-offender auto-approve counts distinct lockout events; site-reported IPs are validated and capped per pull (`CLOCKWORK_BANS_MAX_LOCKOUTS_PER_SITE`, default 200); Control's own egress IPs (`CLOCKWORK_CONTROL_EGRESS_IPS`) and DNS-named fleet servers are never banned; pending review-queue entries are claimed atomically before a ban is issued.
- **Exploit Shield**: signatures no longer match ordinary pages, assets, uploads or relative query parameters (path segments are anchored); 2xx/3xx responses are ignored unless **Ban on success** is enabled; an IP needs several hits (default 3 within 10 minutes) before it is banned; an hourly ban cap (default 30) trips a circuit breaker that switches the shield to observe-only and batches chat notices; ban rows and the firewalls are kept in step; the ban toggle is scoped to Exploit Shield bans and respects observe-only; ban-deciding settings are read fresh in long-lived workers. New settings on the Exploit Shield page: `ban_on_success` (off), `hit_threshold` (3), `hit_window_minutes` (10), `max_bans_per_hour` (30).
- **AiRemedy**: process kills and web-service restarts need approval by default (Tier 2). A PID in a kill/renice/ionice must appear in the run's captured telemetry, must not be 0/1 or a core daemon, and the diagnosis must be younger than `CLOCKWORK_AI_REMEDY_PID_MAX_AGE_MINUTES` (10); realtime ionice and priority-raising renice are refused. WP-CLI fixes are bound to exactly one checked site path and site user, never root. Untrusted text in prompts is wrapped in a random delimiter, and more credential forms are redacted before telemetry is sent to the LLM.
- **Chat alerts**: mentions, links and code fences in site-supplied text are neutralised before they reach Mattermost or Slack.
- **Code snippets**: only a hash of executed code is kept (stored previews are removed), and the entry is no longer mirrored to the client site's activity log.
- **Telemetry** sends only what the disclosure promises: ranges instead of exact counts (`schema_version` 2).
- **Hosting APIs**: Pressable's account-wide bearer token is sent only to the Pressable API host; the GridPane base URL is guarded.

### Added
- `clockwork:companion-tls-check`, `clockwork:ssh-accept-host-key`, `clockwork:remove-wp-config-backups` (`--delete`, `--server`) and the one-off `clockwork:migrate-site-screenshots` (`--apply`).
- **Login-protection-loss detection**: `clockwork:detect-login-protection-loss` (daily 06:45 UTC, `--dry-run`) alerts when a site that should run Gatekeeper has no login limiter at all, and again when it is protected again (chat events `login_protection_lost` / `login_protection_restored`). New Issues category **Login Protection Lost** (critical, pressing by default). The nightly Gatekeeper push now names every site it skips for a missing capability. The first run alerts once for each site already in that state.
- **Instance Not Running**: Control alerts when a server's cloud instance is suspended, locked or powered off at the provider (`servers.provider_state`), with a matching Issues category (critical, emergency by default).
- **Uptime prober self-check**: when a large share of a run's probes fail without an HTTP response, the run is treated as Control's own network problem — no site changes state, nobody is paged, and ops gets one throttled notice (`CLOCKWORK_UPTIME_PROBER_FAILURE_RATIO`, `_MIN_SITES`, `CLOCKWORK_UPTIME_CONTROL_URLS`, `CLOCKWORK_UPTIME_PROBER_NOTICE_THROTTLE_MINUTES`).
- `clockwork:sync-bill-care-plans --allow-mass-off`, and `clockwork:self-update --target=` to install a specific version (default: the release found by the last update check).
- New environment variables, all with safe defaults (see `.env.example` and the env-vars reference): `CLOCKWORK_COMPANION_RELEASE_ZIP_SHA256`, `CLOCKWORK_RENEGADE_RELEASE_ZIP_SHA256`, `CLOCKWORK_RELEASE_ZIP_REQUIRE_CHECKSUM`, `CLOCKWORK_DEV_LOGIN_ENABLED`, `CLOCKWORK_BANS_MAX_LOCKOUTS_PER_SITE`, `CLOCKWORK_CONTROL_EGRESS_IPS`, `CLOCKWORK_GATEKEEPER_UNLOCK_URL`, `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_COUNT` / `_SHARE`, `CLOCKWORK_UPTIME_*` (prober, plain 403, body cap), `CLOCKWORK_UPDATES_PLUGIN_IDENTITY_CHECK`, `CLOCKWORK_UPDATES_STALLED_QUEUE_MINUTES`, `CLOCKWORK_UPDATES_MAX_SNAPSHOT_AGE_HOURS`, `CLOCKWORK_SERVER_UPDATE_MAX_MINUTES` / `_POLL_SECONDS`, `TWILIO_STORM_SITE_THRESHOLD`, `TWILIO_CLIENT_STORM_SITE_THRESHOLD`, `TWILIO_STORM_WINDOW_MINUTES`, `CLOCKWORK_IMPORT_SWEEP_MAX_FRACTION` / `_MIN_ROWS`, `CLOCKWORK_PRESSABLE_SECRET_RECONCILE_ATTEMPTS` / `_INTERVAL`, `CLOCKWORK_AI_REMEDY_PID_MAX_AGE_MINUTES`.
- New docs page: Features → Exploit Shield.
- **SEO — changes made on the pages are logged**: every SEO change made in the back end now writes an action log row with who made it and the before and after values, the same as changes made through Claude: tracked keywords (add, pause, resume, delete), AI visibility prompts, keyword map imports, versions and row edits, a client's profile and competitors, typed AI impressions, and the admin settings (spending caps, rank tracking, site audit, AI visibility, sync). An edit lists only the fields that changed, and a save that changes nothing writes no row. See [Features → SEO module](resources/docs/features/seo.md#what-is-logged).
- **SEO — every keyword gap group on the page**: each group on a client's Research page (missing, untapped, weak, strong, shared, unique) now opens its keywords, with the client's position beside each compared competitor's and filters for text and volume. Only the "missing" group was listed before; the rest needed Claude. It reads stored lists and costs nothing.
- **SEO — AI visibility tab**: each client has an **AI visibility** tab showing, per engine, how many of its prompts mentioned or cited it, competitors on the same prompts, each prompt's latest result, the weekly trend and what each engine answered. Prompts are added and paused there, and admins can delete them; admins choose the engines and frequency on **SEO → Settings**.
- **SEO — AI visibility**: tracked prompts per client, asked weekly of ChatGPT, Gemini and Google AI Mode through DataForSEO. Each answer stores whether the client was mentioned or cited, the same for named competitors, and the domains cited. `clockwork:seo-track-ai` runs hourly; Claude reads results with `seo_ai_visibility` and manages prompts with `seo_ai_prompts_update`. About 40 cents a month for 25 prompts. Not yet run against the live API.
- **SEO — Backlinks tab and backlink gap**: each client has a **Backlinks** tab with totals for it and its competitors, the domains linking to it (all, new, lost, high spam score) and the backlink gap: domains that link to a named competitor but not to the client, bought per competitor (about 4 cents). `seo_backlinks` returns the gap with `show` set to `gap`.
- **SEO — backlinks**: monthly backlink totals for each client and named competitor, and each client's referring domains with new and lost worked out between pulls (`clockwork:seo-snapshot-backlinks`, on the 7th, about 2 cents a domain plus 6 cents per client). Claude reads them with `seo_backlinks`; other domains are bought through `seo_domain_research_fetch`. Not yet run against the live API.
- **SEO — Site audit page and Claude tools**: each client has a **Site audit** tab with the latest crawl's score and issues (worst first, with what to do and the pages affected), the change since the crawl before, a **Crawl now** button that states its top cost, and the crawl history. Admins set frequency, page cap and JavaScript on **SEO → Settings**. Claude uses `seo_site_audit` and `seo_site_audit_run`.
- **SEO — site audit issues and trend**: raw crawl checks become issues with a severity (error, warning, notice), a category, a plain title and a fix, including site-wide ones, and each crawl is compared with the one before (new, fixed, still open). A page the newer crawl did not reach is never counted as fixed.
- **SEO — site audit crawl**: Control crawls each client's whole site through DataForSEO (monthly by default, 500 pages at most, about 8 cents a crawl) and stores every page with the checks it failed, site totals, site-wide findings and a score. `clockwork:seo-site-audit` runs hourly to store finished crawls and start the due ones, inside the site audit cap. Not yet run against the live API.
- **SEO — ranked keywords page**: browse every stored keyword for a client or a competitor from the Research page, with filters for position, text, ranking page and volume.
- **SEO — edit keyword map rows on the page**: each row of the current map has an **Edit** form, and **Add a page** adds one, with live character counts for the title and description. Saves follow the same rules as Claude's edits and are refused if someone else changed the row in the meantime.
- **SEO — tabs, Keywords page and Page audit page**: every client's SEO pages share one tab bar (Numbers, Rankings, Keyword map, Keywords, Research, Page audit, Profile). The new **Keywords** page looks up stored figures for a pasted list, prices and buys the missing ones, and buys and shows keyword idea lists. The new **Page audit** page audits up to 5 pages and keeps the latest result per page. These were reachable only through Claude before.
- **SEO — keyword ideas and Research page**: `seo_keyword_ideas` buys keyword ideas from seed keywords (priced first, about 13 cents per 1,000), stores their figures so they are never bought twice, and re-reads stored lists for free. Each client has a **Research** page with ranking-keyword counts for it and its competitors, discovered competitors, the keyword gap, its top keywords and idea lists, with priced buy buttons inside the research cap.
- **SEO — competitor discovery and keyword gap**: Control can buy the list of domains that rank for the same keywords as a client, and compares a client with up to 5 competitors (missing, untapped, weak, strong, shared, unique) from ranked-keyword lists already stored, at no extra cost. Claude uses `seo_competitors` and `seo_keyword_gap`; a competitor with no stored list is named and left out rather than counted as ranking for nothing.
- **SEO — ranking-keyword counts and ranked keywords**: a monthly count of how many keywords each client and named competitor ranks for (`clockwork:seo-snapshot-domains`, on the 6th, about a cent per domain), and an on-request list of the keywords a domain ranks for. Claude reads them with `seo_domain_overview` and `seo_ranked_keywords`, and buys with `seo_domain_research_fetch`, which prices first and needs the agreed cost. Not yet run against the live API.
- **SEO — keyword map page and Claude tools**: each client has a **Keyword map** page to import a map from CSV, read it with its checks and recommended next page, start a new dated version, fill figures from stored keyword data and download CSV. Claude reads and edits maps with `seo_keyword_map_get` and `seo_keyword_map_update`; edits are all-or-nothing, logged, and can't overwrite a row someone else changed.
- **SEO — keyword map foundation**: dated keyword map versions per client (page, URL, primary and secondary keywords, proposed title and meta, schema, status, notes), with length and duplicate-keyword checks, edits that can't silently overwrite each other, figures filled from keyword data already bought, a recommended next page, and CSV import and export in a general column layout.
- **SEO — page audit**: Control reads a live page on a client's own site (title, meta description, headings, canonical, robots tag, schema types, word count) and Claude can ask for up to 5 at a time with `seo_page_audit`. Only `https` pages on the site's domain are fetched, and a page a firewall blocks is reported as blocked, never as empty.
- **SEO — rank tools for Claude**: `seo_rankings` (latest positions, change, competitors, AI Overview, with filters), `seo_rank_history` (stored checks over time for up to 20 keywords) and `seo_tracked_keywords_update` (add, pause or resume tracked keywords; reports the monthly cost, logs the change, cannot delete). The read tools never spend or call out.
- **SEO — Rankings page**: each client has a **Rankings** page to add tracked keywords (per device, optionally per city), name up to 10 competitors, and see latest position, change, ranking page, competitor positions and AI Overview. Keywords can be paused (history kept) or deleted. Admins choose daily or weekly checks and the depth on **SEO → Settings → Rank tracking**, which shows the expected monthly cost.
- **SEO — rank tracking core**: tracked keywords per client, checked on Google through DataForSEO weekly or daily (default weekly, top 30). Each check stores the client's position, the ranking page, named competitors' positions, the first ten domains, page features and whether an AI Overview cites the client. `clockwork:seo-track-ranks` runs hourly, stores finished checks and queues the due ones, inside the rank tracking spending cap. Not yet run against the live API.
- **SEO — Clients page**: **SEO → Clients** lists every site with an SEO profile (status, last month's Google clicks against the month before, last sync) and has an **Add client** form that needs only a domain. A site that is not in Control yet is added as a plain monitored site, so it does not have to be on a managed server or run WordPress. The form matches the Search Console property the connected Google account can see, and takes the GA4 ID, brand terms and keyword market (country, language, city). A getting-started checklist shows what a new install still needs: Google OAuth client, Google connection, DataForSEO login, first client, Claude access.
- **SEO — DataForSEO connection and keyword metrics**: Control can now buy keyword data from DataForSEO. The API login and password go under SEO on Settings → Integrations; a card on **SEO → Settings** tests the connection, shows spend this month per feature from Control's own ledger, and sets a monthly cap per feature, a total cap and an allowance per person. Two new Claude tools: `seo_keyword_metrics` (stored volume, difficulty, CPC and intent, plus a quote for what is missing; never spends) and `seo_keyword_metrics_fetch` (buys a quote a person approved). Metrics are cached for 30 days. Built against DataForSEO's published specification; not yet run against the live API.
- **Claude access — network endpoint and settings page**: **Settings → Claude access** turns on an endpoint (`/mcp`) that claude.ai and Cowork can connect to, with a one-click setup, the connector details to paste into Claude, a list of who is connected, and disconnect. Each person signs in with their Control account and approves on a consent page every time; revoking a user or changing their password disconnects their Claude. Off by default, and it also needs a public hostname limited to those paths. Adds `laravel/passport`, pinned at 13.7.6. See [Features → Claude access](resources/docs/features/claude-access.md).
- **Claude access (`modules/Mcp`)**: a new module hosting one MCP server that lets Claude read Control, with tools contributed by other modules. SEO adds six: `seo_list_sites`, `seo_month_numbers`, `seo_daily_series`, `seo_search_rows`, `seo_ai_impressions_record` and `seo_site_profile_update`. They read stored data only, return no credentials, and log every change with before and after values. Local use only for now: Claude Code on the Control host over stdio, acting as the user in `CLOCKWORK_MCP_LOCAL_USER`. Adds the `laravel/mcp` dependency. See [Features → Claude access](resources/docs/features/claude-access.md).
- **SEO — Search Console and GA4 sync**: an agency Google connection owned by the SEO module (read-only, connected once as a shared agency account on **SEO → Settings**, refresh token encrypted, one chat alert if Google revokes it), per-site SEO profiles (Search Console and GA4 properties, brand terms, key events, report notes, AI impressions), and `clockwork:seo-sync-google` nightly at 08:10 UTC with a 16-month backfill for new profiles. `/seo/sites/{site}` shows a month against the previous month and last year from stored data only, with "not comparable" across Google's Sept 2025 `num=100` change, provisional months, and missing data never shown as 0. See [Features → SEO module](/docs/features/seo#search-console-and-ga4-sync).

### Changed
- **Client reports are monthly only**; existing weekly schedules are converted.
- `SESSION_ENCRYPT` and `CLOCKWORK_COMPANION_VERIFY_TLS` default to `true`; the Gatekeeper unlock URL has no built-in default.
- AiRemedy kills and web-service restarts default to Tier 2 (approval). Admins can now approve held Auto-Heal runs; switching the AiRemedy mode takes effect immediately.
- Gatekeeper per-site ignore CIDRs are validated like the fleet policy.
- Feedback approval is an admin decision, and reviewed items are frozen.
- `push-update-exceptions` runs after the nightly update run (06:30 America/New_York), and the 01:30 ET fleet snapshot refresh runs in the background so it no longer holds up other jobs due in the same minute.
- **SEO — profile no longer has a Semrush domain field**: nothing read it. The column is dropped by a migration.
- **SEO — no built-in Google account**: the Google sign-in hint is now empty by default and optional, so a new install is not steered to any particular address. Set one on **SEO → Settings** to keep steering sign-in to your shared account.

### Fixed
- **Companion canary verify** asks every canary site for its capabilities over `/health` (the old fallback asked `/detect`, which is contact-form detection and never lists capabilities) instead of trusting the stored list, which could be left over from an older install and let a site whose new install failed pass.
- **SEO**: `seo_site_profile_update` and deleting tracked AI prompts are admin-only; paid DataForSEO calls are never retried, free On-Page result reads bypass the spending lock and retry transient network failures without discarding a paid crawl, a paid call with no answer is counted at its estimate, and check-send-record runs under one lock so parallel calls cannot pass a cap together; starting a site audit takes a per-site lock so double-clicks cannot start two crawls; the page audit pins DNS to the checked addresses; a brand terms re-pull that meets a running sync is re-queued instead of dropped; filtering ranked keywords for `%` or `_` escapes them the same way on MySQL and SQLite.
- **Client reports**: unsent reports follow every recipient change (WordPress, CSV import or Control), including an emptied list; site or client changes hold a report and flag it **Check recipients**; WordPress recipient edits are no longer reverted (the sync compares against a new `recipients_changed_at` instead of the schedule's `updated_at`) and WordPress timestamps from the future are ignored and logged; a recompile cannot replace a report while it is being sent; bulk send skips archived, inactive and no-care-plan sites; the report page survives an archived site and loads no CDN scripts; a killed report run no longer blocks the next day's; client pages show report history, and assigning/unassigning a client there saves.
- **Email authentication**: a failed DNS lookup keeps the previous result instead of raising a false alert; SPF `redirect=` is followed for the terminal qualifier; an include reached by two routes is not reported as a loop; a bare `all` is reported as permissive; client notices go out as one message per recipient.
- **Backup relay**: an off-site archive is recorded only once it is confirmed in storage, non-empty and complete; the SpinupWP relay archives the whole backup run (database and files, as a tar), not just the newest object. Restores surface a Companion 4xx on stage/apply immediately and reject stale staged state.
- **Bill.com**: the care-plan sync no longer switches plans off on an empty or partial answer (refused above `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_COUNT` / `_SHARE`; override once with `--allow-mass-off`); credentials and the enabled switch saved in the UI are honoured.
- **Uptime**: the prober's own network outage no longer marks the fleet down; the default probe User-Agent changed from `Clockwork-Uptime/1.0` to `ClockworkControl/1.0` (configurable via `CLOCKWORK_UPTIME_USER_AGENT`) to avoid appliance WAF bot signatures that match `Uptime`, and explicit HTTP 500 WAF block pages (such as FortiWeb's `The URL you requested has been blocked`) are classified as `probe_blocked` instead of false outages; a 503 with `Retry-After` counts as maintenance only with a real maintenance page or Control's maintenance toggle; a plain web-server 403 is reported as probe blocked rather than up (`CLOCKWORK_UPTIME_PLAIN_403_IS_BLOCKED`), and the notice names 429 vs 403; homepage error signatures no longer trip on articles that mention them, and the skip-body-check flag covers them; the recovery SMS is sent when a paged outage ends via maintenance.
- **Updates**: the theme and plugin slug-collision guard fails closed and also covers bulk updates; waiting for the site lock no longer fails a job, and `failed()` frees only its own lock; the stale-job reaper only fails updates when the queue has stalled or lost them; the nightly loop skips sites that are down, in maintenance or not refreshed tonight; the per-site plugin update goes through the update job; version comparison treats `3.1` and `3.1.0` as equal; "Update now" installs the version the operator was shown.
- **Domains**: the registry auto-renew grace period is flagged, and the registrar's expiry date is preferred.
- **Servers**: reboot times are validated strictly on every path, kept server-local, and a window that has already passed never triggers an immediate reboot; failed runs keep their flags; OS updates run detached with the nginx self-heal always run; block-UA quotes nginx map keys and rolls the whole change back on failure; the WordPress 7 repair never leaves `php-ai-client` moved aside; `drop-orphan-prefix-tables` escapes `_` and refuses overlapping live prefixes; plugin probe failures are reported instead of "no plugins active"; any MySQL client error fails the read, `_` is accepted in `db_host` and wp-config escapes are decoded; Companion installs are serialised per site; Control's self-update is locked, installs the displayed release tag and rolls back consistently; the Cloudflare real-IP refresh backs up the current snippet on every run and reverts to it on failure.
- **Providers and imports**: SpinupWP and Pressable imports refuse to detach the fleet on an empty or truncated listing (`CLOCKWORK_IMPORT_SWEEP_MAX_FRACTION` / `_MIN_ROWS`); the hourly SpinupWP import keeps Linode, Azure and custom provider links it cannot cross-reference; Pressable and GridPane imports no longer take over sites other hosts or operators track, and the GridPane id moved to `servers.gridpane_server_id`; Kinsta and WP Engine installs activate Companion from an absolute path and treat the cache flush as best-effort; Kinsta keeps one generated SSH password per environment, and its connection test no longer passes on 403/429/5xx; non-idempotent provider API writes are not retried after a 5xx or dropped connection; Azure pagination keeps the query string and matches VMs per resource group; Azure and Cloudways share bearer tokens across client instances; Spaces uses the credentials resolved from Settings for every read and reports listing failures.
- **Notifications**: the Twilio SMS storm breaker counts incidents, not messages, and clients get their own limit (`TWILIO_STORM_SITE_THRESHOLD`, `TWILIO_CLIENT_STORM_SITE_THRESHOLD`, `TWILIO_STORM_WINDOW_MINUTES`); Slack accepts workflow and trigger webhook URLs and logs rejections; one failing chat channel no longer stops the others, and AiRemedy alerts work without a server.
- **Modules**: disabling GTmetrix, PageSpeed Insights or Sucuri actually stops their scans; a hosting module cannot be disabled while it still has sites, and degrades safely if that happens; GTmetrix stops polling a test after a permanent HTTP error.
- **AiRemedy**: invalid UTF-8 in telemetry no longer blinds triage or skips the cooldown; the mode is re-read before auto-executing and triage is claimed atomically (no double triage); runs stuck "executing" after a worker crash are reaped; operators no longer see admin-only AiRemedy controls.
- **Bans**: active-ban badges and tiles count only bans still in force; nginx log lines whose `remote_user` contains spaces are no longer dropped.
- **Console**: `--site`, `--server` and `--form` options match by id only when the value is all digits.
- **Docs site**: the staleness checker reports dead `tracks:` entries, expands globbed directories and covers module code.
- **Tests**: the process environment is restored after every test, and an order-dependent mail test is fixed.

### Corrected
- The 1.12.4 entry claimed Trust-On-First-Use SSH host-key pinning had been added to `SshClient`. It had not, and the claim has been removed from that entry. Host-key pinning is actually implemented in this release (see Security → SSH layer).

## [1.12.4] - 2026-11-11

### Security
- **SSH, WP-CLI, & MySQL Hardening**: Replaced live execution of remote `wp-config.php` files with static PHP token parsing, hardened `SiteMySqlClient` (`--disable-local-infile`, INI quoting, and credential newline/leading-dash rejection), restricted custom SSH key paths, and enforced strict POSIX/path validation and shell quoting across Companion, WP Engine, Kinsta, Fail2ban, and console provisioners.
- **Auth, RBAC, Installer Gate, & `.env` Integrity**: Escaped `\$` in double-quoted `.env` values so `vlucas/phpdotenv` cannot interpolate `${APP_KEY}` or other secrets, replaced `preg_replace` backreference hazards with `preg_replace_callback`, enforced `0600` `.env` permissions, required a cryptographic `reopen_token` when `clockwork:installer:reopen` unlocks `/install`, verified Google `email_verified` claims, blocked multi-tenant Microsoft `common`/`consumers` authorities without an explicit tenant ID, rejected OAuth sign-ins on provider ID mismatches, and enforced `'admin'` middleware across privileged settings, credential, server, module, and backup-relay routes.
- **SSRF, Redirects, Sandboxed Previews, & XSS Guards**: Extended `SsrfGuard` to block bracketed IPv6 literals, CGNAT (`100.64.0.0/10`), NAT64 (`64:ff9b::/96`), IPv4-mapped IPv6, 6to4, Teredo, ULA, and link-local ranges; enforced `SsrfGuard` + cross-origin redirect and scheme checks across Companion branding, tarball downloads, Slack webhooks, Pressable backup streams, TurnkeyWP, and GeoIP lookups; sandboxed EmailAuth preview iframes (`sandbox=""` + CSP `sandbox`); escaped JSON strings assigned via `.innerHTML` and Alpine `@js(...)` expressions; validated SSO redirect hosts and internal `return_to` paths; and hardened `AiRemedy` (`<untrusted_telemetry>` prompt isolation, `RemedyExecutor` `ServerSiteContext` enforcement, allowlisted systemd units, and `ActionLogger` settings auditing).

### Fixed
- **Maintenance Mode & Comment Moderation Normalization (`ClockworkCompanionClient`)**: Merged nested `maintenance_mode` and `comments` response fields to the top level so the site dashboard accurately reflects active maintenance mode and comment counts across both Companion (`1.43.2`) and Renegade (`1.1.4`).
- **Admin-AJAX Plugin & Theme Upgrade Fallback (`ClockworkCompanionClient`, `UpdatesController`)**: Added SSO-authenticated `admin-ajax.php` upgrade fallbacks for commercial plugins/themes whose updaters only register hooks inside `wp-admin`, fixed noisy-body JSON salvage (`salvageJsonBody`), and exposed target versions in batch update status responses.
- **WP-CLI Path Redaction Bug (`ServerTelemetryCollector`)**: Anchored `-p` password redaction with `(?<=^|\s)-p` so `--path=/sites/...` arguments in server telemetry are no longer mangled.
- **Backup Manifest Enumeration & Stream Validation (`BackupArchiveEnumerator`, `ArchiveSiteBackupJob`, `GlacierUploader`)**: Indexed `.manifest.json` sidecars in a two-pass scan so archive keys sorting before `.manifest.json` retain their metadata, rejected 0-byte backup streams before S3 upload, and surfaced S3 presigning errors instead of returning mock URLs in production.
- **Installer HTTP Status Preservation (`bootstrap/app.php`)**: Preserved `403`, `404`, `419`, and `429` status codes on `/install*` routes instead of converting them into `500` responses.

## [1.12.3] - 2026-11-06

### Added
- **Client Reports — Every report waits for approval** (on by default): the monthly run compiles and checks every report but emails nothing; operators send them from the Reports list. Switch it on or off on the Scheduling tab (`client_reports.require_approval`, logged as `client_report_approval_changed`).
- **Client Reports — Approve & send all ready / Send selected** on the Reports list: send every Ready to send report of the period, or the ticked ones (held ones included), up to 25 per press, skipping outdated, replaced and already-sent reports.

### Changed
- **Client Reports — Report schema 8**: unsent reports compiled before the checks below are outdated and must be recompiled before they can be sent.
- **Client Reports — More reports held for review before the first unattended run (Dec 1)**, each one a client email that would otherwise have been wrong or unexplained:
  - a Sucuri SiteCheck hit (malware or a blocklisting) on a site whose malware row comes from a clean Companion scan;
  - a core-file or blocklist problem earlier in the month that a later clean check hides;
  - no malware scan or blocklist check finished all month while those scans are switched on;
  - a vulnerability list older than 48 hours, or an installed plugin whose vulnerability lookup has never succeeded (the refresh now records each plugin's last successful lookup);
  - the uptime monitor blocked (HTTP 429) for an hour or more, or maintenance mode for 2 hours or more, in total (both count as up);
  - every listed backup files only, or the latest backup read failed or finished before the month ended;
  - a care plan switched off after the month ended (the month is now compiled for it, not skipped).
- **Bill.com care-plan sync** logs each care-plan flip as a local `care_plan_toggled` entry (not mirrored to wp-admin).
- **Client Reports — Schedule form** no longer offers "Weekly" for new schedules (every run reports on the previous calendar month).

### Fixed
- **Confirm dialogs** submit through the button that was clicked, so its `formaction` and value survive the dialog (a button's value was re-added as a hidden field, which stayed behind when the page came back from the browser's back button).
- **Client Reports — Schedule form**: unchecking **Enable** had no effect, and saving a paused schedule switched it back on.
- **Client Reports — Recipients**: editing a schedule's recipients now updates its unsent reports (Send used the list the report was compiled with); addresses are de-duplicated ignoring case; sends to one report are locked, so a double click or a hand send during the scheduled run can't email anyone twice; Send on an already-sent report says so first; a draft-mode Run no longer compiles a second live report beside a sent one; `client_reports.client_email` holds long recipient lists.
- **Client Reports — Email content**: updates run from a site's Updates tab show the plugin's name instead of the raw log line; vulnerable plugin names no longer show HTML entities; a speed test with no score is skipped instead of showing a red 0/100; requests with no visits count as suspect traffic; uptime is rounded down, so a short outage never reads 100%; the inbox preview text follows the template's sections; a site added late on Nov 1 (a 25-hour day in New York) is no longer held as a partial month.
- **Client Reports — Backups**: a SpinupWP run's database half is stored on its own (`site_backups.database_bytes`), so a broken dump can't hide behind the files.
- **Client emails — Logo**: a logo uploaded in Settings is embedded from Control's disk; a relative or Control-host logo URL is never linked (it showed as a broken image).
- **Client Reports — Recipient push** no longer writes an older Companion snapshot back over a newer one.
- **Plugin updates from a site's Updates tab** are logged in the update jobs' wording ("Plugin updated: Name 1.0 → 1.1").

### Upgrade notes
- Run `php artisan migrate` (`site_backups.database_bytes`; `client_reports.client_email` becomes text), then `php artisan clockwork:record-site-backups` and `php artisan clockwork:refresh-plugin-vulnerabilities` once.
- Report schema 8 marks every unsent report outdated: run `php artisan clockwork:recompile-held-client-reports --outdated` (never sends).
- Approval is on by default after deploy: from the next run nothing is emailed until someone sends it. Run `npm run build` (confirm dialog change).

## [1.12.2] - 2026-11-06

### Added
- **Favicon**: browser tabs, bookmarks and iOS home-screen shortcuts show the Clockwork clock mark (`favicon.svg`, a multi-size `favicon.ico` replacing the empty placeholder, and `apple-touch-icon.png`), linked from the app, install, sign-in and client report pages.

### Upgrade notes
- No migrations. After updating, hard-refresh the browser (browsers cache favicons aggressively).

## [1.12.1] - 2026-11-06

### Added
- **Client Reports — Clients tab**: `/client-reports` opens on every client grouped by care plan ("Care plan clients — reported monthly" first, "No care plan" collapsed), with each site's care-plan badge, schedule, recipients and a six-month report history whose cells open that month's report. Care plan / No care plan / All, Needs attention / A–Z order, search and filters; a page per client with its full report history, previous/next client and a client switcher. A "Client reports" link sits in each site's dashboard header.
- **Client Reports — Send test to me**: emails a report's exact client email only to the signed-in operator, marked `[TEST]`, without changing the report or its schedule. Send now spells out who receives the report and that a schedule's first send switches it to sending clean reports automatically.
- **Client Reports — Schedules for care-plan sites that have none**: one-click (and "Create all") schedules from the Clients and Scheduling tabs; Scheduling lists care-plan schedules first and folds away the ones that won't send.
- **Client Reports — Reports list** (now `/client-reports/reports`): one period at a time with replaced copies hidden, filters for status, hold-reason category and search, summary counts that act as filters, reason chips, labelled actions, and "Recompile all outdated / selected" (never sends).
- **Client Reports — Report preview toolbar**: operator-only previous/next through the filtered list, Email version, Recompile, Print, Test to me and Send (disabled with the reason), keyboard shortcuts, and review reasons grouped by category with links to the site's dashboard tab. The email version page uses the app layout with HTML and plain-text tabs.
- **Client Reports — Mark findings reviewed**: an operator can mark a held report's review-tier malware findings (never `issues_found`) as reviewed with a note; both emails then read "Reviewed — no threat found", and the mark survives Recompile while the scan is unchanged.
- **Updates made outside Control are recorded**: snapshot changes write informational `plugin_update_observed` / `theme_update_observed` / `core_update_observed` activity (local only, never mirrored to the client's wp-admin, no effect on streaks or pauses).
- **Client Reports — Recompile held drafts without sending**: a **Recompile** action (reports list and operator preview) and `clockwork:recompile-held-client-reports` (`--outdated`, `--site`, `--dry-run`) rebuild an unsent scheduled report for its own period from current data, supersede the old copy and re-check it for review. Neither ever sends email. Unsent reports compiled under older rules (schema < 6) can't be sent until recompiled; the history shows **Outdated: recompile**.
- **Uptime — Probe-blocked state**: a site that answers the monitor with HTTP 429 (rate limiting) as many times in a row as the failure threshold moves to `probe_blocked` instead of down. No downtime, down alert or client email; one ops chat notice after a configurable number of hours (default 6, Monitoring → Settings), new `uptimeProbeBlocked` chat event.
- **Malware scans — New PHP file in uploads notice**: a chat notice (`phpInUploadsDetected`) fires once for each PHP file that newly appears under `wp-content/uploads`, diffed against the previous scan, so a dropped file is noticed without re-alerting on long-standing ones. Companion scans now set `has_malware_hit`, so the malware alert fires for them too.
- **Backup relay — Per-site failure state**: each site keeps its last relay attempt, last error and failing-since time (shown on the site's Backups card).

### Changed
- **Pressable traffic** is recorded at 04:45 UTC, before the 06:00 client-report run, for every Pressable site (with or without Companion), so a reported month's last day is complete.
- **Performance scans**: the weekly rotation gives each site a fixed weekday from its domain (enrolments no longer reshuffle everyone), adds a month-end catch-up for care-plan sites with no scan that month within the daily GTmetrix budget (`CLOCKWORK_GTMETRIX_DAILY_CREDITS`), and starts a baseline scan on enrolment or when a care plan is switched on.
- **Nightly plugin updates** run at most once per local (America/New_York) date, so the DST fall-back night no longer queues a second batch; `--force` overrides.
- **Client Reports — Email**: sent From the configured address under the report brand's company name; outage and coverage dates use `CLOCKWORK_REPORTS_TIMEZONE` (default America/New_York); one show/hide rule now drives the HTML email, the plain-text part and the preview/PDF.
- **Client Reports — Recipient import** creates schedules for sites without a care plan disabled unless `--include-no-care-plan` is passed, and each scheduled run logs (`client_report_skipped`) the schedules it skipped for having no care plan.

### Fixed
- **Client Reports — Report content verified against real data**: the greeting uses the recipient's first name only when there's one recipient who is a known contact, otherwise "Hi there,"; update dates use the report timezone; updates applied outside Control are listed and "no updates were needed" is never claimed; the agency's own Companion/Renegade plugins and updates that didn't stick are left out; "Malicious visitors blocked" excludes false-positive bans and shows only when lockouts reached Control all month; a care plan switched on mid-month starts the coverage period; outages of an hour or more hold the report; uptime is coloured by value; the plain-text email matches the HTML (data transferred, backup kinds); review reasons give exact figures. The preview, printout and public page use the same wording as the email. Report schema is now 7.
- **Client Reports — wp-admin** no longer shows reports as active for a site without a Control schedule.
- **Vulnerabilities — Exact-version advisories** (`== X`) no longer match every older release; a migration repairs existing rows.
- **Updates — Theme identity guard**: the nightly updater holds back a theme update that would install a different wordpress.org theme sharing the folder name (e.g. over a custom child theme), lists it in the nightly summary and announces it once; it doesn't count as a failure.
- **Client Reports — Accuracy fixes from an audit of a month of held drafts**:
  - The support URL never falls back to Control's own (private) URL; the settings form rejects localhost/private URLs. Period lengths are whole days.
  - Sites enrolled mid-month are measured from when they were added (uptime from when monitoring began), say so, and are held as partial-month reports.
  - Rate-limited monitor checks (HTTP 429) aren't downtime; an open block at month end holds as "monitor was blocked", not "still down".
  - A malware scan that stopped early shows "Partial scan", never "No malware found"; an earlier in-period hit, the finding kinds and scan id are given to the reviewer; matches on the scanner's own signature file are ignored.
  - The WordPress core-files row is left out on hosts with no way to run the check; "Threats blocked" appears only when measured, and "at the server" only where a fail2ban jail exists.
  - Vulnerable-plugin holds match plugins by slug and fire when a waiting update would fix the plugin or its updates are paused; a month where updates were waiting but none applied is held.
  - Backups: database dumps far smaller than the database are held as suspect; a relay that has been failing, began mid-month, or missed many days is held with the reason.
  - Traffic gets a status (ok / partial / suspect / no data / unsupported) and is shown only when complete and believable (e.g. not when every request comes from a load balancer's IP).
  - Failed contact-form checks hold the report; live tests say the site "reported sending" the email rather than "delivered", and template, module and docs wording no longer promise inbox delivery checks.
  - The preview lists core, theme and plugin updates, has a Contact forms section, and keeps staff names and operator notes off the printout and public page. Report schema is now 6.
- **Uptime**: HTTP 429 answers no longer mark a site down; during a real outage they don't close and reopen it (which re-sent down alerts and client emails every cycle).
- **Plugin updates**: vulnerable plugins are queued first (advisories now match on the plugin directory); auto-paused plugins are retried once per new release or security fix (7-day back-off, not for licence/offer failures), and a successful update lifts the pause and clears the wp-admin notice. Real upgrader errors (not writable, unauthorized download, bad/missing package) are recorded with a `reason_code` instead of "no longer offered", and repeated file-permission failures pause the site once with one alert instead of pausing every plugin.
- **Backup relay**: can't be enabled for a site whose Companion lacks `backup-create`, and such sites fail with an actionable message; a stale archive hash is no longer paired with a newer archive.
- **Malware scans**: finding paths are normalized to the WordPress root, so suppressions and the own-scanner exclusion work on every host layout (`clockwork:suppress-malware-path --kind`); SSH scans prove each check finished, so timeouts, cut-off output or a missing docroot no longer read as clean.
- **Contact form tests** no longer skip days: daily/weekly due checks use a grace window instead of a strict 24h/7d cutoff.
- **Pressable traffic** no longer overwrites earlier history with zeros for days the API returned no data.
- **Bill.com syncs** match invoice domains after normalization (including a leading `www.`) and recognise every TLD the fleet uses; archived-site domains and collisions are reported separately.
- **Scan coverage**: standalone (custom-host) sites are marked as WordPress (with a backfill migration and a snapshot self-heal), and the nightly core-checksum run skips sites with no shell transport instead of failing every night.

### Security
- **Upgrader output redaction**: licence keys, tokens and signed download URLs in WordPress upgrader output are redacted before update results are stored, logged, sent to chat or mirrored to Companion (including `clockwork:backfill-companion-action-log --reset-since` re-pushes of older rows).

### Upgrade notes
- Run `php artisan migrate` (new columns on `sites`, `plugin_update_jobs` and `plugin_update_failure_streaks`, and a backfill of `sites.is_wordpress` for standalone Companion sites).
- Run `php artisan clockwork:sync-bill-customers --dry-run` and `clockwork:sync-bill-care-plans --dry-run` and review the output before the next real sync: normalized matching can link `www.` sites and change care-plan flags.
- Refresh held client-report drafts with `php artisan clockwork:recompile-held-client-reports --outdated --dry-run`, then without `--dry-run`. It never sends.
- Set `CLOCKWORK_GTMETRIX_DAILY_CREDITS` to the GTmetrix plan's daily credits (default 10). Optionally set `CLOCKWORK_REPORTS_TIMEZONE`.
- Stored `plugin_update_jobs.messages` and `action_logs.details` rows written before this release still contain unredacted upgrader output; scrub them separately.
- After deploy: `npm run build` (new Tailwind classes in the Client Reports views) and clear the view cache. Report schema 7 marks every unsent report outdated: run `php artisan clockwork:recompile-held-client-reports` (never sends). `/client-reports` now opens the Clients tab; the reports list moved to `/client-reports/reports`. Run `php artisan queue:restart` so workers load the observed-update hook. The app host needs HTTPS access to `api.wordpress.org` for the theme identity check.

## [1.12.0] - 2026-11-04

### Added
- **SEO module (`modules/Seo`)**: new home for SEO tooling. Its first page, `/seo` (gear menu → SEO), lists every monitored site's search engine indexability, with blocking production sites first and counts of each state. It reads the existing indexability watchdog's data, so it makes no new requests to client sites. See [Features → SEO module](resources/docs/features/seo.md).
- **Client Reports — Import report recipients (`clockwork:import-report-recipients`)**: loads per-site report recipients from a CSV (site domain + email columns, e.g. the ManageWP export) into report schedules; dry run unless `--apply`.
- **Exploit Shield Module (`modules/ExploitShield`)**:
  - **Automated Honeypot & Probe Defense**: Automatically inspects threat logs and probe attempts in real-time and retroactively (`clockwork:exploit-shield-scan`), matching high-confidence exploit signatures (environment files, webshells, sensitive configs) with zero false-positives.
  - **Rolling Jail Bans & Expiration Pruning**: Automatically applies server firewall bans (`BlockedIp`) with configurable durations (1h, 24h, 7d, 30d, permanent) and prunes expired bans via scheduled `clockwork:exploit-shield-prune` (every 15m).
  - **Exploit Shield Settings Hub (`/settings/exploit-shield`)**: Centralized management with global kill-switch, observe-only vs. enforcing modes, manual IP unbans, IP allowlists, and per-server override configurations.
  - **GeoIP & IP Inspector**: Built-in inspector component (`x-exploit-shield-ip-inspector`) with IP lookup, country flags, and ASN organization details.
- **TurnkeyWP Hosting Integration (`modules/TurnkeyWp`)**:
  - Dedicated TurnkeyWP hosting module with API client (`TurnkeyWpClient`), server import command (`clockwork:import-turnkeywp`), and automatic cloud provider reconciliation.
  - Settings modal, service rate limiting, and remote SSH key authorization (`clockwork:turnkeywp-authorize-ssh`).
- **Server Credentials — Password View & Copy**:
  - Added visibility toggle and instant clipboard copy button for stored server SSH passwords in `/dashboard/servers/{server}/credentials`.
- **Companion Branding — Weekly Self-Heal (`clockwork:push-companion-branding --verify`, Mon 06:50)**:
  - Detects and re-pushes drifted white-label branding across the fleet (`CompanionBrandingManager::DRIFT_KEYS`), and pushes branding during Renegade/standalone enrolment.
- **SMS Compliance**:
  - Added mandatory A2P 10DLC compliance disclosures to notification settings and a public `/sms-opt-in` redirect.
- **Client Reports — Hold for review**: a report that hasn't reached anyone is checked first. An auto schedule keeps it as a draft, not emailed, when the malware scan, core files or blocklist check flagged something, backups weren't found or couldn't be checked, the site was still down at month end, or a plugin with a known vulnerability has an update waiting. History shows **Needs review** and the operator preview lists why; drafts get the same flags; re-running recompiles and marks the older unsent copy **superseded** (it can't be sent). Clean reports still send themselves.
- **Backup history recording (`clockwork:record-site-backups`, daily 05:30)**: records each site's backups from its real source (Pressable's backup API, SpinupWP's DigitalOcean Spaces bucket, our own S3 archives) into the new `site_backups` table, plus a `site_backup_checks` row per site saying whether the read worked. Rows are kept after the source prunes them. The run exits as failed (and logs each site) when any read fails, so Scheduled Jobs shows it.
- **Client Reports — Backups list**: the report now lists the last 10 days of the period's recorded backups (one row per day, with size) and how many days that month had one. The section is hidden from clients when none were found, when backups stopped before the last 10 days, or when the read failed, and the preview says which.
- **Client Reports — Uptime outage list and blocklist check**: the 5 most recent outages with start time and length (flagged when one began before the period or was still open at its end), and a "Spam & malware blocklists" line from the latest in-period blacklist scan.
- **Client Reports — A schedule's first report is always held for review**: so a new client's first email is checked before it goes out. Send it by hand from the history table; after that, clean reports send themselves. Draft-mode schedules are unaffected.
- **Client Reports — Email version of a report** (`/client-reports/{report}/email`): the email exactly as the client gets it, with the To and Subject lines and any review reasons, linked from the report preview. The preview lays some sections out differently, so this is what to check before sending.
- **Docs**: new [Features → Client reports](resources/docs/features/client-reports.md) page and an internal tracker for the module's open issues.

### Changed
- **Server Updates — Safe `apt-get upgrade`**: Switched the server update execution pipeline from `dist-upgrade` to standard `upgrade` to safeguard against unexpected kernel removals and breaking distro shifts, with targeted `--server` option support.
- **Dependencies**: Bumped `vite` to `8.3.5` and `symfony/http-foundation` to `8.1.9` to resolve high-severity audit advisories.

### Fixed
- **Companion — Query-String Signing (`X-Clockwork-Signature-V2`) & Cache Busting**:
  - Signed GET requests now carry a unique `_cw` timestamp query parameter and `Cache-Control: no-cache` header to prevent intermediate proxy/FastCGI caching of signed REST responses.
  - Added `X-Clockwork-Signature-V2` header signing canonicalized query parameters for Companion 1.40.0+ compatibility.
- **Client Reports — Partial send failures no longer re-email everyone**:
  - Each successful delivery is recorded on the report (`client_reports.sent_to`) as it happens. A scheduled run that fails for some recipients keeps the schedule due, and the next run resumes the same report and emails only the recipients still missing, with no duplicate emails and no duplicate report rows. The history table shows **Partly sent**.
  - The `clockwork:send-client-reports` command and the schedule's **Send now** button now share one code path (`ScheduledReportRunner` + `ClientReportSender`).
- **Client Reports — Sending a report from the history table**:
  - Reports with several recipients (every multi-recipient scheduled draft) can now be sent: the comma-joined `client_email` is split and each address is emailed. A report with no saved address prompts for one instead of failing.
- **Client Reports — Reports no longer present unchecked things as passing**:
  - **Known plugin vulnerabilities** are now matched against the vulnerability feed (`PluginVulnerabilityMatcher`). Previously every report said "None", because it read a snapshot key that is never written. Shown "as of" the snapshot date, or "Not checked" when there is no plugin list.
  - **Backups** are only claimed when a backup was actually recorded inside the report period (see *Backup history recording* below). A care plan flag or the host alone no longer counts, and the "Host Automated Snapshots" wording is gone.
  - **WordPress core files** shows the latest completed in-period checksum scan, or "Not checked this month" (it used to default to "Ok"). The row is left out for non-WordPress sites, and the preview's hard-coded "Clean / Passed" tile is gone.
  - **Contact forms** counts `success` runs (it looked for `ok`, which is never written, so every tested site showed "0% delivered"). The pass rate is null when nothing ran.
  - **Performance** only uses tests run inside the report period (Pressable's own reports are dated by when Pressable ran the test).
  - Failed security scans no longer count as "scans run", and the warning count now matches `warning`/`issues_found`.
  - **Uptime** measures real outage length (down → up, clamped to the period, SLA-exempt outages skipped). It used to read a non-existent `duration_seconds` column and count every outage as 5 minutes.
  - **Contact forms** only claims "delivered" for live runs whose email was actually sent. Lab runs (email suppressed) are shown as "accepted N of M".
  - New **Malware scan** row (latest in-period Companion malware scan, else SiteCheck), so flagged findings are no longer hidden behind an all-clear section.
  - The vulnerability line reads "Not checked" when the vulnerability feed hasn't refreshed in 48h, and notes matches in inactive plugins.
  - Reports now carry `meta.schema_version`. Older stored reports no longer re-show "None found" vulnerabilities or a wrong "0% delivered".

- **Backup Relay — Unhosted sites are backed up again in `external_agent` mode**: `clockwork:backup-relay-run --direct-only` is now scheduled daily (04:30) in that mode. Before, nothing triggered Companion's direct-to-S3 upload, so these sites only got manual Backup Now archives. Direct-to-S3 sites are no longer sent to the external agent, which can't reach them.
- **Security — Blacklist check now covers serverless sites**: `clockwork:check-blacklists` selected only sites on a monitored server, so Pressable and custom-hosted sites (58 of the 72 scheduled report sites) were never checked and their reports said "Not checked this month". It now uses the same `hostMonitored()` scope as SiteCheck.
- **Client Reports — Reports are for care-plan sites only**: scheduled sending and **Send now** skip sites without a care plan (they get no nightly updates or scans, so the report would claim "Everything was already up to date" while updates waited). Such schedules are marked in the list, and each month without a care plan is skipped rather than caught up later.
- **Client Reports — No "already up to date" while updates are waiting**: when nothing was applied but the Companion snapshot shows plugin updates waiting (e.g. premium plugins whose updates keep failing), the email says "No updates were applied this month". A plugin with a known vulnerability and a waiting update holds the report for review.
- **Performance — Pressable sites are read nightly**: Pressable runs its own Lighthouse test about once a month per site and we can only read the latest. Under the weekly rotation a new report could sit unread for up to three weeks, so many Pressable sites had no speed score in the month their client report covered. `--host-reports` (05:05 mobile, 05:15 desktop) now reads every Pressable care-plan site nightly, at no GTmetrix cost, and the rotation covers only GTmetrix/PSI sites. Client reports date these results by when Pressable ran the test, not when we read it.
- **Client Reports — Speed scores from GTmetrix are labelled desktop**: our GTmetrix plan has no phone emulation, so its scans filed as "mobile" were shown to clients as mobile scores.
- **Security — The malware scan no longer flags Companion's own scanner**: on sites where Companion is a regular plugin rather than an mu-plugin, its `MalwareScanner.php` (which lists every signature it looks for) was reported as a webshell, turning the site red and the client report to "Issues flagged". Only that folder is excluded.
- **Client Reports — "Threats blocked" is only shown when something reports blocks**: a site with no lockout source reporting to Control (Gatekeeper or Limit Login Attempts Reloaded) no longer tells the client "0 threats blocked".
- **Client Reports — The operator preview uses the brand colour**: its header was plain white, so the report colour (and the white logo) only showed in the email. It now has the same branded banner, kept when printed or saved as a PDF.
- **Client Reports — "Data transferred" is left out when the host reports no byte counts** (Pressable's traffic feed has none), instead of telling the client "0 MB".
- **Client Reports — Updates list** leaves out runs that changed nothing: re-runs that ended on the version they started from ("1.5.3 → 1.5.3"), "Plugin already up to date" runs and "Translations updated: 0 package(s)". The site's WordPress version is read from the correct snapshot key.
- **Backup Relay — The scheduled sweep honours the Backup Now / restore locks**: it skips a site that's mid-restore or already running Backup Now, and holds that site's backup lock while it works so a restore can't be staged underneath it. Failures in the 04:30 direct pass are logged and posted to chat.
- **Client Reports — No understated backup count in the first month**: Pressable keeps about 8 days of backups, so in a month we started recording part-way through, "Backed up on 9 days this month" understated it. The month's count is now only given when our records cover the whole period; otherwise the email says the site is backed up and lists the recent days. The preview notes when records start.
- **Client Reports — The Security intro no longer says we "block attackers at the server"** on sites where nothing reports blocks.
- **Client Reports — The report preview no longer says "All software components were up-to-date"** while updates are waiting or weren't checked, matching the email. The preview is what prints as the PDF.
- **Client Reports — No second copy of a report that was already sent**: the scheduled run now reuses a period's report once it's been sent (for example finished by hand after a failed run), so the next morning's run, **Send now** or `--force` no longer recompile it and email everyone again.
- **Client Reports — "Already up to date" only when nothing was waiting**: waiting theme and WordPress core updates now count (only plugins did), an update applied after the period counts as waiting at its end, and a Companion snapshot more than 48h older than the period end makes the state unknown and holds the report for review.
- **Client Reports — Uptime only for sites the probe actually checks**: sites on ignored or staging servers, or with an ignore-listed domain, no longer show "100% uptime, checked around the clock". A site the probe should check but hasn't lately is held for review. The preview follows the same rule.
- **Client Reports — Report period on the 29th–31st**: the period (and the Generate form's default dates) used `subMonth()`, which overflows into the current month (Send now on Dec 31 compiled December). It now uses `subMonthNoOverflow()`.
- **Client Reports — The scheduled batch exits as failed when a site's report crashes or a recipient's email fails**, so Scheduled Jobs shows it (a mail outage used to look like a green run); it always reported success.
- **Client Reports — The plain-text email no longer HTML-escapes** client names, notes and plugin names ("O&#039;Brien &amp; Sons"). The Email version page now shows the plain-text part too.
- **Client Reports — Sending a partly sent report by hand** only emails the recipients who don't have it yet, instead of everyone again. A held or draft report sent by hand now stamps its schedule's `last_sent_at`.
- **Security — A partial vulnerability-feed refresh no longer drops matches**: `clockwork:refresh-plugin-vulnerabilities` keeps the existing entries of any plugin whose lookup failed (and lists them), instead of deleting the whole table and re-inserting only what it fetched. A run where every lookup fails changes nothing and exits as failed.

- **Companion & Renegade Downloads — GitHub Releases Fallback (`/renegade/download` & `/companion/download`)**: Self-hosted Clockwork Control instances without local `~/Projects/clockwork-renegade` or `~/Projects/clockwork-companion` source checkouts now automatically stream the latest official `.zip` release package from GitHub Releases (`clockwork.renegade.release_zip_url` / `clockwork.companion.release_zip_url`) instead of returning HTTP 500.
- **Companion Installers — Automatic Renegade Cleanup on Migration**: `PressableCompanionInstaller` and `CompanionInstaller` now reset `companion_variant = 'companion'` and deactivate/remove any legacy `clockwork-renegade` files when a site is migrated from external hosting to Pressable or SpinupWP.
- **Bundled Plugin Versions**: Bumped default Clockwork Companion version to `1.43.1` and Clockwork Renegade version to `1.1.3` (preserving active plugins in-place during upgrades and fixing WPForms contact form health checks).

## [1.11.0] - 2026-10-14

### Added
- **Email Auth — Client Notice Composer (`/email-auth/domains/{domain}/notify`)**:
  - New "Compose email" action inside each domain's drawer in `/email-auth` opens an interactive composer prefilled with recipient contacts from clients owning sites on that apex domain, a customizable operator note, and granular finding checkboxes (warnings/failures pre-checked, informational optional).
  - White-labeled email delivery matching Client Reports branding (custom primary brand header background and embedded logo CID), plain-English explanations via `FindingExplainer`, direct operator `mailto:` reply handling, and full action logging (`email_auth_client_notice_sent`).
- **Client Reports — Full Inline Report Emails**:
  - Monthly client maintenance report emails now render the entire report inline: branded header with embedded logo CID, at-a-glance metrics tiles, updates list with clean plugin titles, uptime, security scans, Core Web Vitals performance, traffic stats, backups, and work logs.
  - Plain-text email alternative and direct support mailto call-to-action (eliminating unreachable localhost links).
- **AiRemedy — Chronic Server Saturation Detection**:
  - Added trailing 48-hour spike tracking (`recent_spikes_48h`) across monitored servers.
  - Servers encountering $\ge 5$ spikes in 48 hours receive an advisory alert in the incident diagnosis summary recommending infrastructure resizing or edge/CDN caching over repeated worker termination.

### Changed
- **AiRemedy — Autonomous Healing Resilience & Telemetry Hardening**:
  - **Graceful Ephemeral PID Handling**: Commands like `kill`, `pkill`, `renice`, and `ionice` returning exit code 1 (`No such process`) because an ephemeral spike process concluded naturally before SSH execution are now treated as non-fatal notices; subsequent remediation steps (cache flushes, service reloads) proceed uninterrupted.
  - **PHP-FPM Service Unit Normalization**: Automatically rewrites hallucinated per-site service units (e.g. `systemctl reload php8.3-fpm-<site>.service`) into the canonical system-wide unit (`php8.3-fpm`), avoiding exit code 5 service unit not found failures.
  - **Diagnostic Command Filtering**: Enhanced `WatchServerSpikes` to ignore diagnostic probe commands (`ps aux`, `top`, `grep`) from being misclassified as runaway rogue processes.
  - **Debounce & Maintenance Task Detection**: Extended CPU spike persistence threshold from 20s to 60s, and excluded routine scheduled maintenance tasks (`wp-cron`, `wp backup`, `mysqldump`, duplicity, composer) from triggering unnecessary remediation runs.
  - **Outcome Classification Accuracy**: Adjusted automated evaluation so runs executing corrective actions that restore system health are accurately scored as `ai_resolved` rather than `self_resolved`.

### Fixed
- **DigitalOcean CPU Metrics Post-Reboot Resilience**:
  - Enhanced `DigitalOceanMetricsParser::percentCpuUsed()` to detect Linux counter resets (`/proc/stat` jiffies) when droplets reboot mid-polling window. Utilization is now calculated across synchronized post-reboot data points instead of discarding the entire window and reporting an "Unknown" status for 15 minutes.
- **Client Report Monthly Schedule Drift**:
  - Fixed a schedule calculation bug where monthly client reports drifted forward by one day on each recurring cycle; monthly schedules now reliably snap to midnight on the 1st of each month.
- **Security & Dev Dependencies**:
  - Resolved npm security advisories in `shell-quote` (GHSA-pqg4-j6r4-53mv) and `source-map-js` (GHSA-68fv-2mgg-jv7q) via `concurrently 10.0.6`, `shell-quote 1.12.0`, and `source-map-js 1.2.2`.
  - Bumped dev dependencies: `vite` to `8.3.2` and `@biomejs/biome` to `2.5.15`.

## [1.10.3] - 2026-10-04

### Changed
- **Command Center rail — collapsible groups**: Operations, Configuration and Modules are now collapsible and **closed by default** (Workspaces stays open). A group opens automatically when it contains the current page, remembers each operator's open/closed choice, and is ignored when the rail is shrunk to icons so every icon stays reachable. The Operations heading shows the AiRemedy review badge while closed.

### Fixed
- **`/clients` heading** rendered as "Clients &amp;amp; Recipients" — the page header component escapes its title, so the view's pre-escaped `&amp;` showed literally.

## [1.10.2] - 2026-10-04

### Added
- **Command Center rail — Modules group**: the desktop left rail now lists every enabled module's page (Code Snippets, Clients, Client reports, Mattermost/SMS notifications, Email Auth, Feedback, Bill.com sync, …) under a **Modules** heading — the same list as the mobile Menu sheet. Collapsed-rail tooltips and current-page highlighting included.
- **Modern Studio top bar — Operations dropdown**: the Operations tab opens a menu with Capacity, Fleet Updates, Maintenance and AiRemedy (the separate AiRemedy tab is folded in; its review badge stays on the tab).

### Fixed
- **`/clients` and `/clients/{id}` returned HTTP 500 on every request** — both pages included a `client-reports::_tabs` partial that never existed. Removed; render tests added.

## [1.10.1] - 2026-10-04

### Added
- **Reorderable Site Settings Modules (`/sites/{site}/settings`)**:
  - Full drag-and-drop handles and accessible keyboard/mobile up/down arrow buttons on all 10 site settings cards (`Cert details`, `Cloudflare`, `WordPress security`, `Server tools`, `Care plan`, `Uptime monitoring`, `Site status`, `Companion mu-plugin`, `Contact forms`, and `Gatekeeper`).
  - Asynchronous database persistence per-site via `PATCH /sites/{site}/settings-layout` saving to `sites.settings_layout` (JSON column).
  - DOM-preserving node reordering ensuring all existing forms, inputs, modals (probe subscriber modal, cert editor, gatekeeper override editor), and event listeners remain fully interactive when rearranged.
  - "Reset default layout" one-click action restoring the canonical module order with live toast feedback.
  - Model helpers `Site::DEFAULT_SETTINGS_LAYOUT` and `resolvedSettingsLayout()` ensuring newly added modules seamlessly append to custom layouts.

### Changed & Removed
- **Full LLAR Sunsetting & Gatekeeper Transition**:
  - Completely removed the legacy `modules/Llar` package, its provider registration, and module catalog entry.
  - Retired `clockwork:install-llar` artisan command, `LlarInstaller` service, and `POST /sites/{site}/install-llar` endpoint.
  - Cleaned up obsolete `llar_installed` chat events and notifications across Slack, Mattermost, and Webhooks.
  - Refactored `WordPressPluginsController` (`/settings/wordpress-plugins`) to replace LLAR column and install buttons with native **Gatekeeper** status (`Active` / `Inactive`) and a dedicated "Missing Gatekeeper" filter.
  - Retired legacy LLAR database scraping (`fromTable()`, `fromOptionRow()`); `LlarLockoutPuller` now pulls strictly from Gatekeeper REST (`/wp-json/clockwork/v1/lockouts`) and native `clockwork_lockouts` fallback table.
  - Updated settings ingest, weird stats, companion settings, and site security cards to standardize on Gatekeeper as the sole native login brute-force protection layer.
- **Server Fleet UI Simplifications**:
  - Removed the global "Add Server" button from the top-right application layout header across all pages, keeping server provisioning localized to the `/servers` directory page header.
  - Simplified the table view mode label on `/servers` from "Data Grid" to "Grid" to cleanly balance the "Cards" view mode toggle.
  - Simplified the single-provider sync button on `/servers` from "Refresh Servers" to "Refresh" to eliminate redundancy.
  - Simplified the tag management button on `/servers` from "Manage Tags" to "Tags".

### Fixed
- **Sites Directory Companion Plugin Status Pill Color**:
  - Restored the active Companion/Renegade status pill on the `/sites` directory list view to `status-green` (with `status-yellow` when unreachable/stuck) instead of grey `status-unknown`, establishing color consistency where green denotes active/healthy services and grey signifies inactive or unmonitored states.
- **Mobile Navigation Drawer Icon Consistency**:
  - Unified icon colors in the mobile navigation drawer to brand blue (`text-[var(--color-brand)]`) across Issues, Monitoring, AiRemedy, and Settings.
  - Replaced missing `fa-envelope-shield` icon with valid Font Awesome Free `fa-solid fa-envelope-circle-check` across EmailAuth navigation, Quick Jump, and service logos.
- **Scheduled Jobs Dashboard & Recording Reliability (`/settings/scheduled-jobs`)**:
  - Fixed false-failure reporting on background scheduled jobs (`->runInBackground()`) where `ScheduledTaskFinished` dispatches with a `null` exit code upon process launch; `RecordScheduledTaskResult` now properly records background launches as successful and listens to `ScheduledBackgroundTaskFinished` to update the final exit code and status once complete.
  - Eliminated duplicate event listener registration in `AppServiceProvider` that caused every scheduler event to be recorded twice in `scheduled_job_runs`.
  - Added robust exception handling around `SshClient::exec` in `WpPluginDetector` so unreachable or firewalled hosts do not crash `clockwork:detect-wp-plugins` with an unhandled `RuntimeException`.
  - Wrapped S3 bucket existence checks in `PullBackupRelayReport` and `PressableBackupsReport` in `try / catch` blocks to gracefully handle AWS 403 Forbidden errors or network interruptions without aborting scheduled reports.
  - Corrected historical false-failure rows in the database so the Scheduled Jobs dashboard accurately reflects real operational status.

## [1.10.0] - 2026-10-03

### Added
- **EmailAuth Module (`modules/EmailAuth`)**:
  - Standalone modular package categorized under `security` in `ModuleCatalog` (`clockwork/email-auth`).
  - **DNS-over-HTTPS (DoH)**: Resolves TXT and MX records via Cloudflare (`cloudflare-dns.com`) with automatic fallback to Google Public DNS (`dns.google`), bypassing host resolver caching, preventing transient false positives, and providing deterministic test fixtures. Includes `NativeDnsTxtResolver` alternative.
  - **SPF Validation (`SpfValidator`)**:
    - Strict RFC 7208 single `v=spf1` record enforcement (duplicate SPF records flagged as hard failures).
    - Recursive expansion of `include:` and `redirect=` mechanisms with lookup counter enforcing the 10-DNS-lookup limit (warns at 8–10, fails at >10).
    - Circular include loop detection and void lookup counter (>2 flagged).
    - Qualifier grading (`-all` / `~all` pass; `?all` warn; `+all` or missing qualifiers fail).
    - Flags deprecated `ptr` lookups.
  - **DMARC Validation (`DmarcValidator`)**:
    - Queries `_dmarc.{apex}` for RFC 7489 policy records.
    - Policy enforcement grading (`p=reject` / `p=quarantine` pass; `p=none` advisory warning).
    - Validates `rua` aggregate report destination tag presence; records `pct` and `sp` tags.
  - **DKIM Selector Probing (`DkimValidator`)**:
    - Probes standard industry selectors (`google`, `selector1`, `selector2`, `k1`, `s1`, `s2`, `mx`, `smtp`, `pm`, `mandrill`, `default`, `dkim`).
    - Configurable per-domain custom DKIM selectors via UI.
    - Missing probes produce advisory `unknown`/`warn`, never false negatives.
  - **Parked / Non-Sending Domain Evaluation**: Recognizes absent or null MX (`0 .`), adjusting recommendations to `v=spf1 -all` and `p=reject`.
  - **Fleet Hub (`/email-auth` / `/security/email-auth`) & Slide-Over Inspector**:
    - Centralized subtab under the unified **Security** hub (`Scans`, `WP Admins`, `Email Auth`, `Bans`).
    - **Global Fleet Scan ("Scan all domains")**: On-demand background verification scan across all monitored apex domains (`POST /email-auth/scan-all`).
    - **Single Domain Re-scan & Soft Deletion**: Instant re-scan from drawer (`POST /email-auth/scan`) and domain soft-deletion (`DELETE /email-auth/domains/{domain}`) automatically excluding deleted domains from weekly scans.
    - Slide-over drawer with one-click copyable raw records, plain-English findings, suggested fix records, custom selector management, and per-domain ignore toggles.
  - **State-Transition Chat Alert (`email_auth_degraded`)**:
    - Fires to Slack and Mattermost ops channels exclusively when a domain degrades from pass/warn to fail.
  - **Weekly Scanning**: `clockwork:check-email-auth` scheduled Mondays at 04:00 UTC (respects soft-deleted domains).
- **Real-User Core Web Vitals (Chrome UX Report / CrUX Field Data)**:
  - Direct integration with Google's Chrome UX Report API (`ChromeUxReportClient`) independent of lab scan engines.
- **Settings & Operations Card Reordering**:
  - Drag-and-drop handles and accessible up/down shift controls on all 5 Settings & Operations category cards (`Agency Branding`, `Fleet Policies`, `Integrations & Alerts`, `Operations & Tools`, `System & Workspace`).
  - Order persistence via `localStorage` (`cw_settings_cards_order`) with zero-FOUC initial script render and a one-click "Reset default order" action.

  - Storage in `site_field_metrics` table tracking 75th percentile values for LCP, INP, CLS (`cls_p75_x1000`), FCP, and TTFB across `phone` and `desktop` form factors over rolling 28-day windows.
  - Core Web Vitals overall pass status (`cwv_pass`) and histogram distribution buckets (`good_pct`).
  - First-class `no_data` state for low-traffic sites (HTTP 404 from CrUX API), rendered informatively without triggering scan failures or circuit breakers.
  - UI integration: "Real users, last 28 days" card on `/sites/{id}?tab=performance` with Google threshold badges, and CWV pass badge on the Site Overview widget.
  - Client reports: `ClientReportCompiler::compilePerformance()` now populates real-user Core Web Vitals and TTFB in monthly client reports.
  - Weekly collection command `clockwork:collect-field-metrics` scheduled Sundays at 05:30 UTC.
- **AiRemedy Accuracy Reporting, Outcomes & Review Queue (G1 & G2)**:
  - **Accuracy Report (`/ai-remedy/accuracy`)**: Complete diagnostic performance reporting displaying operator verdict distributions, percent correct, cost metrics (cost per run, cost per correct diagnosis), allowed-maintenance precision, and a deployment readiness scorecard.
  - **Operator Verdicts**: Authenticated operators can review incidents on the drawer or `/ai-remedy/runs/{id}` and submit verdicts (`correct`, `partial`, `wrong`, `unsure`) with optional notes, logged immutably in `action_logs`.
  - **Automated 60-Minute Resolution Outcomes (`OutcomeClassifier`)**:
    - Evaluates incidents 60 minutes post-diagnosis using `server_metrics` for server spikes and `site_uptime_events` for site outages, cross-referencing human operator interventions in `action_logs`.
    - Classifies runs into `self_resolved`, `human_resolved`, `persisted`, `escalated`, or `unknown`.
    - Calculates "would have acted, but self-resolved" to highlight unnecessary remediation proposals.
    - Scheduled command `clockwork:ai-remedy-evaluate-outcomes` running every 15 minutes.
  - **Review Queue & Auto-Expiration**:
    - "Needs review" filter on `/ai-remedy` incident log.
    - Real-time unreviewed run count badge on the main navigation AiRemedy link.
    - Scheduled command `clockwork:ai-remedy-expire-unreviewed` running hourly to expire unreviewed Copilot incidents after 24 hours.
  - **Sudo Password Age Tracking**:
    - Added `servers.ssh_password_updated_at` tracking when passwords are set or imported.
    - Prominent password age indicator and 90-day rotation warning on `/servers/{id}/credentials`.
- **Auto-Ignore Plugins on Repeated Update Failures (Phases 1–2)**:
  - Consecutive nightly update failure tracking per site and plugin slug (`plugin_update_failure_streaks`).
  - Automatic insertion into `plugin_update_ignores` with machine-generated audit note once streak reaches threshold (default 5).
  - Synchronized exception pushing to Companion and Renegade (`clockwork:push-update-exceptions`), rendering update coverage notices and paused update indicators in WordPress `wp-admin`.
  - State transition alerts via `plugin_update_auto_ignored` chat event.
  - One-click "Resume Management" in Control to unignore, reset streak counter, and clear wp-admin notices.
- **AiRemedy Setup & Service Limits Integration**:
  - Registered `ai-remedy` in `ServiceRateLimitRegistry` with official OpenRouter vendor limits (200 requests/minute, 45s timeout, concurrency 2, delay 100ms, retry attempts 2, and aliases `airemedy`, `openrouter`).
  - Added `openrouter_api_key` definition (`OPENROUTER_API_KEY`) to `EnvCredentialManager` for direct `.env` persistence without database storage.
  - Added AiRemedy configuration and run detection to `SetupController::detectInUse()` to prevent false `Needs Config` indicators when `OPENROUTER_API_KEY` is present.
  - Added dedicated `fa-wand-magic-sparkles` brand icon in `resources/views/components/service-logo.blade.php` for AiRemedy (and `fa-envelope-circle-check` for EmailAuth).
  - Canonicalized `openrouter` and `airemedy` aliases in `IntegrationCredentialsController::test()` to support in-modal on-demand connection testing.
- **Global Stray-Process Test Guardrail**:
  - Global `Process::preventStrayProcesses()` in `tests/TestCase.php` ensuring no test can spawn unmocked CLI commands or background child processes.

### Changed
- **Fleet-Wide Visual Hierarchy & UX Cleanup**:
  - **Servers Dashboard (`/`)**: Replaced duplicate provider refresh forms in Metric Card 4 with genuine OS Maintenance telemetry (`$patchCounts['patches']` and `$patchCounts['reboots']`) with direct deep link to fleet updates.
  - **Maintenance History (`/maintenance-history`)**: Consolidated stacked Month picker card and Filters card into a single compact toolbar card with inline submit and instant filter clearing.
  - **Fleet Server Updates (`/operations/server-updates`)**: Promoted "Re-poll Fleet" into the page header actions with `btn-pill-nav` and confirmation modal, removing the standalone single-button toolbar card.
  - **Capacity (`/capacity`)**: Removed duplicate jump buttons from header actions, keeping all jump shortcuts and site counts in the dedicated toolbar directly above the tables.
  - **Monitoring (`/monitoring`)**: Removed cramped inline buttons from Metric Card 3 ("Currently down") and added a clean quick filter toolbar below the search bar.
  - **Updates (`/updates`)**: Standardized unstyled text links in header actions with `btn-pill-nav` button pills.
  - **Issues (`/issues`)**: Removed duplicate "Priorities" button from the toolbar (retaining "Fleet Priorities" inside Screen Options), and streamlined the header subtitle.
  - **Sites Directory (`/sites`)**: Simplified list view metadata by moving host/server to a clean secondary line under the domain and removing the gray host pill, eliminating the dense badge wall.
  - **Security Scans (`/security/scans`)**: Replaced the 4-line explanatory banner paragraph with an expandable `Schedule & details` disclosure to bring metric rollup cards right below the tab strip.
  - **Feedback & Backlog (`/feedback`)**: Consolidated 4 duplicate prompt CTAs into page header actions, removed the 160px implementation banner, streamlined card action footers, and suppressed the floating pin overlay on `/feedback`.

## [1.9.2] - 2026-10-02

### Added
- **Per-site alert subscribers and multi-channel client notifications**:
  - Support subscribing client contacts to individual care-plan sites (`site_notification_subscribers` pivot table; migration `2026_10_02_100000_add_client_fields_to_notification_recipients_table`).
  - Added dual notification channels with granular toggles per recipient: SMS (`notify_sms`) and Email (`notify_email`).
  - Reassuring, non-technical SMS messaging formatted specifically for client contacts (`TwilioSmsNotifier::dispatchClients()`) without operational jargon, stack traces, or server internals.
  - Transactional HTML & plain-text client email notifications for site outages and recoveries (`SiteDownClientMail` and `SiteUpClientMail`).
  - Reorganized `/settings/notifications` into distinct **Team On-Call Rotation** (schedule + off-windows) and **Client Alert Contacts** (site subscriptions + channel toggles) sections.
  - Added inline **Alert Subscribers** management card (Card 6) directly on the per-site Settings tab (`/sites/{site}/settings`), allowing one-click subscriber assignment and inline client contact creation.
- **AiRemedy unknown site path protection**:
  - Held autonomous fixes that target unknown or mismatched site paths on fleet servers (`ServerSiteContext`).

### Changed
- Bumped `vite` from 8.3.0 to 8.3.1.
- Bumped `league/commonmark` to 2.10.3.

## [1.9.1] - 2026-09-30

### Added
- **Hide AiRemedy runs.** Tick runs on `/ai-remedy` and **Hide selected** to dismiss them from the incident log without deleting anything; a **Hidden (N)** tab lists them with **Unhide selected**. Stats and total cost still include hidden runs. Adds nullable `ai_remedy_runs.hidden_at` / `hidden_by_user_id` (migration `2026_09_30_000001`).
- **Bulk delete AiRemedy runs.** Admins can tick incidents on `/ai-remedy` (or "Select page") and **Delete selected** (`DELETE /ai-remedy/runs`). Runs that are executing right now are kept. Executed fixes keep their immutable `ai_remediation` action-log entry, and each deletion is logged as `ai_remedy_runs_deleted`.

### Fixed
- **AiRemedy Copilot approvals now work.** 1.9.0 documented Interactive Copilot as "review the findings and click Approve & Execute", but incidents recorded in Copilot mode (from the spike watchdog, `PollServers`, or site-down detection) had no way to approve or run the fix. The incident drawer and run page only displayed commands, and the only way to execute was the on-demand Diagnose window, all-or-nothing.
  - New **Review & run** panel on the `/ai-remedy` incident drawer, the run page (`/ai-remedy/runs/{id}#review`), and the Diagnose window: per-command checkboxes with safety tiers (Tier 1 pre-ticked, Tier 2 unticked + confirmation, Tier 3 not selectable), inline editing re-checked by `CommandSafetyGuard`, and per-command exit codes.
  - `POST /ai-remedy/runs/{run}/execute` accepts `selected: [{index, command}]` (legacy `commands` still accepted) and records each proposed command's decision (`run` / `edited` with the original / `skipped`), per-command results, and the approving admin in the `ai_remediation` action log.
  - New `RunApprovalPolicy` shared by the endpoint, `RemedyExecutor`, and the views. The executor now refuses (409) Shadow/simulation runs even via hand-crafted requests, runs that already ran or are running (atomic claim — each diagnosis executes at most once), diagnoses older than 2 hours, and a second concurrent fix on the same server (per-server lock). Blank commands are rejected.
  - Copilot chat alerts (`ai_remedy_triaged`) link to the run's review panel.
  - **sudo now works on servers without passwordless sudo.** AiRemedy sent `sudo …` as-is, so on most fleet servers every sudo command failed with "a terminal is required to read the password". It now uses the server's stored SSH/sudo password the same way Server Updates does (`CW_SUDO_PW` → `sudo -S`, NOPASSWD first). The password never appears in the command text and is scrubbed from saved output.
  - **Service restarts go through the SpinupWP API** on SpinupWP-managed servers (`POST /servers/{id}/services/{php|nginx|mysql|redis}/restart`), with no SSH or sudo; the panel shows each command's route. `reload` commands stay on SSH (SpinupWP has no reload endpoint), and view-only SpinupWP disables the API route.
  - **Site commands used made-up paths.** The AI prompts' own example taught `wp … --path=/var/www/<site>/htdocs`, and server-spike diagnoses were never told the real sites. Spike telemetry now includes each site's domain, SSH user, and docroot (`wordpress_sites`); both prompts require those exact values. `ServerSiteContext` also checks every `wp … --path=` and `.maintenance` command (proposed or edited) against the server's real sites and users. Mismatches can't be ticked or run (422), and the panel offers a one-click corrected command when the intended site is clear.
- **AiRemedy triage alert crash for site-down incidents without a linked server** (`$run->server->name` on null).
- **Manual Diagnose stored the LLM's self-reported safety tier** instead of the tier `CommandSafetyGuard` enforces, so tier badges could disagree with what the guard would allow.
- **Mobile layouts**: site lists (`/sites`, server Sites tab) stack server/IP metadata under the domain and condense status pills; the Updates grouped view protects plugin/theme titles; dense tables (monitoring, server updates, issues, capacity, security, bans) scroll horizontally instead of compressing; AiRemedy incident runs and Forensics stack on small screens.

## [1.9.0] - 2026-09-29

### Added
- **AiRemedy Autonomous Healing & Incident Triage Module (`modules/AiRemedy`)**:
  - Built an AI-driven server triage and self-healing engine powered by OpenRouter (Claude Sonnet 4.5 default; Haiku 4.5 / GPT-4o / DeepSeek selectable) with zero database storage of credentials (written strictly to `.env`).
  - **Shadow Mode (`watch_mode`)**: Passive observability default that logs complete incident forensics, root cause analyses, and suggested remediation commands without executing anything on production infrastructure.
  - **Continuous Spike Watchdog Monitoring**: Added `clockwork:watch-server-spikes` scheduled console command that monitors 5-minute rolling averages for CPU (>85%), RAM (>90%), and disk (>95%) saturation across the entire server fleet.
  - **Allowed Maintenance Classification & Noise Filtering**: Automatically recognizes routine background maintenance workloads (such as SpinupWP `rclone` S3 backups, `mysqldump`, `logrotate`, `borgbackup`, `restic`, `duplicity`). Displays an **Allowed Maintenance** status badge and provides an option to automatically mute chat notification spam in Slack and Mattermost.
  - **Gentle Resource Priority Tuning (`renice` & `ionice`)**: Formulates non-destructive process deprioritization (`sudo renice -n 19 -p <PID>` and `sudo ionice -c 3 -p <PID>`) for heavy maintenance tasks rather than corrupting backups or exports with abrupt process kills.
  - **Configurable Remediation Safety Tier Matrix**: Interactive Kanban-style 3-column drag-and-drop board under Settings (`/ai-remedy/settings`) allowing operators to organize 13 standard remediation actions into **Tier 1 (Safe / Autonomous)**, **Tier 2 (Cautious / One-Click Approval)**, and **Tier 3 (Prohibited / Blocked)** via drag-and-drop or instant dropdown selectors.
  - **Permanent Security Floor**: Non-negotiable security guardrails permanently locked in Tier 3 with 🔒 indicators (`rm -rf /`, `mkfs`, `fdisk`, `DROP DATABASE`, `curl | bash`, `chmod 777 /`, `/etc/sudoers` modifications) that can never be moved or bypassed.
  - **Cooldown & Denial-of-Wallet Guardrails**: Implemented an automated cooldown engine (`clockwork.ai_remedy.cooldown_minutes`, default 30 min) to prevent repeated triage loops and runaway API token spend during sustained incidents.
  - **Allowlist-Guarded SSH Self-Healing**: Implemented deterministic backend validation (`CommandSafetyGuard`) with strict `^...$` regex anchors, metacharacter bans (`;`, `&`, `|`, `$`, `` ` ``, `>`, `<`, `\n`), independent backend safety tier calculation (eliminating LLM self-certification trust inversion), and restricting autonomous execution strictly to Tier 1 Safe actions.
  - **Incident Simulation & Diagnostic Studio**: Built web and CLI tools to simulate high-load incidents (OOM, Disk Pressure, PHP-FPM Saturation, Nginx Failure) against real server telemetry to evaluate triage recommendations safely.
  - **Forensic Telemetry Redaction**: Added automated regex scrubber in `ServerTelemetryCollector` stripping passwords, bearer tokens, private keys, and sensitive query strings before telemetry is stored or sent to the LLM.
  - **Operations Navigation & Tabs Integration**: Positioned AiRemedy as a first-class feature in the main application navigation and Operations tab bar (`/operations`) alongside Fleet Updates, Maintenance History, and Capacity Planning.
  - **In-App Documentation**: Added complete operator and runbook guide at `/docs/features/ai-remedy` and `/docs/integrations/openrouter`.
- **Fleet Updates, Server Patching & Reboot Engine**:
  - Resolved counter ambiguity between "Patches Available" and "Reboot Required" across server headers and fleet updates views.
  - Added full package update inspection and batch patching with scheduled reboots and automated health verification.
  - Dedicated Maintenance History log tracking update runs and reboot timelines.
- **Universal QuickJump & Global Search**:
  - Implemented ⌘K global command palette indexing servers, sites, modules, settings, diagnostics, and tools with instant keyboard navigation.
- **Fleet-Wide Security Hardening**:
  - **Module CSRF & Session Protection**: Attached `web` and `active` middleware groups to all routes in `modules/CodeSnippets`, `modules/ClientManagement`, `modules/SiteMaintenance`, and `modules/CommentModeration`, ensuring `ValidateCsrfToken` and `EnsureUserIsActive` are strictly enforced across all modular POST/PUT/DELETE actions.
  - **Installer Gate Auto-Sealing**: Hardened `EnforceInstallerGate.php` so unauthenticated visitors cannot access setup wizard routes (`/install/*`) if active user accounts exist in the database, automatically resealing the gate sentinel unless explicitly unlocked via `php artisan installer:reopen`.
  - **Public Report Token Rate Limiting**: Added `throttle:60,1` on `GET /reports/view/{token}` in `modules/ClientReports` to prevent token enumeration.
  - **Automated Security Architecture Tests**: Created `tests/Feature/Security/ModuleSecurityMiddlewareTest.php` asserting that all module routes permanently register the `web` middleware group and enforce administrator authorization on sensitive actions.
- **Visual Feedback & In-App Collaboration Module (`modules/Feedback`)**:
  - Built a first-class, toggleable feedback module enabling operators and team members to right-click any UI element across the control panel to create contextual notes and bug reports.
  - Automatically captures deep technical context in the background: route name, controller action, target Blade view, CSS selector path, HTML tag, element text snippet, viewport dimensions, user info, and theme mode.
  - Placed interactive numbered visual pins (`①`, `②`, `③`) directly on live screens over target elements, with an Atarim-style popover supporting threaded back-and-forth discussions, replies, status changes (`Open`, `In Progress`, `Resolved`, `Dismissed`), and element pulsing highlights.
  - Built a centralized **Feedback Backlog** dashboard at `/feedback` with metric counters (Total, Open, In Progress, Resolved), category and route filters, search, inline reply threads, direct "Jump to Pin" navigation, and status toggling.
  - Added a one-click **"Copy Claude Prompt"** generator on both the live popover and backlog cards that produces a complete, copy-paste-ready Markdown prompt containing user reports, full discussion transcripts, and exact code locations for instant implementation in Claude or Antigravity.
  - Full module lifecycle gating: toggleable in `/settings/modules`. When disabled, zero overlay markup, zero right-click interceptors, zero API polls, and no navigation items are loaded.
- **Monitoring Screen Options & Table Pagination**:
  - Added a WordPress-style "Screen Options" pull-down drawer to the `/monitoring` dashboard, enabling operators to customize table pagination (default: 50 items per page, presets for 25, 50, 100, All, or custom numeric entry), persisted in `localStorage` (`cw_monitoring_per_page`).
  - Added interactive table pagination controls (Previous, Next, page number windowing, and status indicators) integrated with real-time client-side search filtering.
  - Extracted inline monitoring scripts (~290 lines) into a modular, typed component `resources/js/components/monitoring-page.ts` registered in Alpine (`monitoringPage`).
- **Permanent User Deletion from Allowlist**: Added `DELETE /settings/users/{user}` (`UsersSettingsController::destroy`) and interactive confirmation modal to permanently remove users from the allowlist (both revoked and active teammates). Guards prevent self-deletion and removing the last administrator, invalidates stored sessions, and logs `TYPE_USER_DELETED`.
- **Per-Site Uptime Re-check on Monitoring Dashboard**: Added an on-demand "Re-check" button to each row in the `/monitoring` sites table, enabling operators to trigger an instant HTTP probe for any individual site via AJAX with live spinner feedback and in-place status badge / counter updates.
- **Frontend Modularization & TypeScript Extraction**:
  - Extracted monolithic inline page scripts into modular, typed components under `resources/js/components/` and `resources/js/charts/`: `sitesPage` (`sites-page.ts`), `wpPluginsManager` (`wp-plugins-manager.ts`), `trafficCharts` (`traffic-charts.ts`), `performanceTrendChart` (`performance-chart.ts`), and `serverMetricsChart` (`server-metrics-chart.ts`).
  - Consolidated all 6 inline `<script>` handlers on the Issues console (`resources/views/dashboard/issues.blade.php`) into `resources/js/components/issues-dashboard.ts` (`initRecheckHandlers()`), managing AJAX probes for down sites, server health, SSL certificates, SEO preflight, domain expiration, and server reboot/package patching.
  - Streamlined `resources/js/app.js` into a lean 48-line entry point registering Alpine components and initializing system services.
  - Added TypeScript type definitions (`resources/js/types/index.d.ts`) covering global window helpers, `confirmModal`, `alertModal`, and Alpine components.
  - Added standard header docblocks across all exported chart and component modules for developer context.
- **Bundled ECharts & Elimination of CDN Scripts**:
  - Replaced Chart.js and date-fns loaded via `cdn.jsdelivr.net` with bundled, tree-shaken Apache ECharts across Traffic, Performance, and Server Stats tabs.
  - Interactive charts include automatic resizing, theme alignment, and lifecycle cleanup (`$cleanup`) on component unmount.
  - Eliminated external CDN script dependencies fleet-wide.
- **Developer Tooling & Quality Gate**:
  - Integrated Biome for sub-60ms linting and formatting across frontend JavaScript, TypeScript, and JSON files.
  - Configured TypeScript compiler (`tsc`) with non-emitting typechecking.
  - Added unified Composer scripts: `composer format` (Pint + Biome), `composer check` (Pint + PHPStan + Biome + `tsc`), and `composer gate` (check + full Pest test suite).
  - Hardened `.githooks/pre-commit` combining 5-layer defenses: filename pattern guards (`.env*`, `*.swp`), local client denylist scanner, `gitleaks` staged secret scanner, Pint PHP formatting, and Biome + `tsc` frontend checks.
  - Configured `composer setup` to automatically activate `.githooks` via `git config core.hooksPath .githooks`.
  - Updated `README.md` and `CONTRIBUTING.md` developer onboarding documentation with the new quality commands and pre-commit hook workflow.
- **Internal Developer & Testing Documentation**:
  - Added `/docs/internal/developer-guide`: comprehensive architecture breakdown, directory layout, and conventions for new engineers.
  - Added `/docs/internal/testing-playbook`: testing standards, command reference, and authentic test double patterns for `SshClient::exec`, `SiteCommandRunner::run`, and `Http::fake`.
- **Architecture Invariant Hardening**:
  - Expanded `ArchitectureTest.php` to assert all 31 provider and feature module ServiceProviders extend `Modules\Core\ModuleServiceProvider`.
  - Added `@method` docblocks for custom query scopes on `Site` and `Server` models for strict static analysis.

## [1.8.1] - 2026-09-27

### Added
- **Gatekeeper Modular Architecture (`modules/Gatekeeper`)**: Extracted Gatekeeper into a first-class modular package with `GatekeeperServiceProvider`, registered in `ModuleCatalog` under `security`. Gatekeeper is **optional, not forced**: opt-in by default (`enabled: false`), can be enabled/disabled via `/settings/modules`, and supports granular per-site overrides and third-party SSO bypasses.
- **Command Alias & Single-Site Targeting**: Added `clockwork:pull-lockouts` alias to `PullLlarLockouts` command; added `--site=<id|domain>` filter to `clockwork:gatekeeper-rollout` for single-site migrations.
- **`clockwork:gatekeeper-rollout` covers Companion sites still on LLAR**: the rollout now targets both sites with no Companion and Companion-installed sites where LLAR is still active (`--scope=all|no-companion|llar`). It upgrades Companion when it lacks the `gatekeeper` capability and re-reads `/health` before proceeding, and adds `--force` for unattended runs.
- **`Site::gatekeeperEnabled()` / `gatekeeperProtected()` / `loginUnprotected()`**: one definition of "Gatekeeper is the effective lockout layer" (capability + per-site override or fleet default) shared by Weird Stats, the WordPress Plugins page, the LLAR installer, and the protected-plugins guard.
- `llar_retired` action-log type recorded when the rollout removes LLAR from a site.

### Changed
- **Phase 3 Fleet Migration Complete**: 88 out of 88 targeted sites successfully migrated to Gatekeeper. Companion verified, Gatekeeper per-site override persisted and pushed to WordPress, LLAR deactivated, and LLAR plugin files deleted across all active client sites.
- **Phase 4 & 5 UI Rebranding & LLAR Module Deprecation**:
  - `modules/Llar` marked as `STATUS_DEPRECATED` in its manifest.
  - `clockwork:install-llar` gated behind `ModuleStateResolver::isEnabled('llar')` with deprecation notice.
  - Legacy "Install LLAR" button hidden on site settings when Gatekeeper is active or LLAR module is disabled.
  - Rebranded LLAR labels to Gatekeeper / Login Lockouts in Ingest Settings, Review Queue sources and icons, Server Sites tab, and Companion Unlock Hub.
- **Gatekeeper counts as login protection**: Weird Stats' coverage matrix gains a Gatekeeper column and its "Both" / "Neither" and "Unprotected sites" figures treat a Gatekeeper-enabled site as protected. The WordPress Plugins page gets a Gatekeeper tile, a Gatekeeper state in the LLAR column, and no longer counts Gatekeeper sites as "Missing LLAR" or "No protection".
- **LLAR can be removed from Gatekeeper sites**: `CompanionProtectedPlugins::guardDestructive()` takes an optional site and exempts LLAR only when `gatekeeperEnabled()` is true. `ClockworkCompanionClient::togglePlugin()` / `deletePlugin()` pass their site through.

### Fixed
- **Rollout enable was not durable**: `clockwork:gatekeeper-rollout` pushed `enabled=true` without persisting a per-site override, so the nightly `clockwork:push-gatekeeper-settings` (fleet default off) would have turned Gatekeeper back off the next morning. The override is now written before the push.
- **LLAR re-install on Gatekeeper sites**: `LlarInstaller::process()` returns `skipped-gatekeeper` (HTTP 409 from the per-site button) and `clockwork:install-llar --all-missing` excludes Gatekeeper-protected sites, so neither path can put LLAR back after the migration.
- **Module off actually means off**: with the Gatekeeper module disabled, `clockwork:push-gatekeeper-settings` now logs a single skip and exits 0 instead of reporting every site as "failed to sync" (and failing the nightly schedule), and `/settings/gatekeeper` (index, update, sync) redirects to the Module Directory rather than only hiding its tab link.

## [1.8.0] - 2026-09-27

### Added
- **Gatekeeper: Native WordPress Login Protection & Lockout Orchestration**:
  - Replaces external Limit Login Attempts Reloaded (LLAR) dependencies with native Clockwork Gatekeeper integration bundled into Clockwork Companion 1.39.1+ and Clockwork Renegade 1.0.4+.
  - **Fleet Settings Hub (`/settings/gatekeeper`)**: Central configuration for fleet-wide lockout thresholds, progressive backoff windows, extended lockouts, customizable 429 lockout response messaging, support links, and IP allowlists.
  - **Per-Site Gatekeeper Overrides**: Sites can inherit agency fleet defaults or define granular threshold, backoff, and copy overrides via the site settings tab.
  - **Signed HMAC REST Synchronization**: Central dispatch of Gatekeeper configuration (`clockwork:push-gatekeeper-settings` and scheduled sync) directly to WordPress instances over HMAC-SHA256 authenticated REST endpoints.
  - **Serverless Lockout Ingestion**: `clockwork:pull-llar-lockouts` now pulls active lockouts via REST `GET /wp-json/clockwork/v1/lockouts`, enabling full lockout tracking, automated IP banning, and review queue ingestion for Pressable and other serverless hosting environments with no SSH or direct MySQL access.
  - **Database Migration**: Added `gatekeeper_settings` JSON column to the `sites` table.
- **Demo Mode Configuration**: Added `CLOCKWORK_DEMO_MODE` environment variable and `config('clockwork.demo_mode')` toggle.
- **Fleet Health Verification (`clockwork:verify-canary-health`)**: Post-deploy sanity command probes homepage and `/wp-login.php` for every canary site (or `--all-installed` for the full fleet). Gracefully handles Cloudflare bot-challenge 403s and redirect chains; exits non-zero only on genuine failures.
- **Policy Denylist for Fleet Deploy**: Added `builtlikeclockwork.com` to `companion.excluded_domain_suffixes` so internal staging sites are permanently excluded from all fleet commands without `--force`.
- **GatekeeperRollout Safe-Install Guard**: `clockwork:gatekeeper-rollout` now skips Gatekeeper enablement and LLAR deletion on any site that never had LLAR active, preventing accidental login-lockout behavior on clean sites.

### Fixed
- **Gatekeeper Companion & Renegade Version Alignment**: Corrected minimum version requirements. Gatekeeper officially ships with Clockwork Companion 1.39.1+ and Clockwork Renegade 1.0.4+ (corrected from earlier 1.38.4 / 1.0.3 pre-release notes).
- **Gatekeeper Ingest SQL Fallback**: Fixed `LlarLockoutPuller::fromGatekeeperTable()` to strictly query `WHERE unlock_at IS NOT NULL AND unlock_at > UTC_TIMESTAMP()`, ensuring non-locked attempt-tracking rows (`unlock_at IS NULL`) are not ingested as active lockouts.
- **Advanced Navigation & Agency Gating**: Companion 1.39.1 and Renegade 1.0.4 fold Notifications into Advanced sub-tabs (8 primary tabs) and gate sensitive configuration, bulk unlocks, cache flushes, and credentials behind `Menu::currentUserIsAgency()`.

## [1.7.4] - 2026-09-24

### Added
- **Install updates from the Issues page**: the *Patches available* card now has an **Install updates** button per server and an **Install updates on all N** toolbar action with an optional server-local *Reboot at* time. Both queue `apt-get upgrade` through the existing fleet `queueBulk` endpoint (which now answers JSON with queued ids and per-reason skip counts) and flip rows to a `queued` state in place. Rows already in flight or lacking SSH credentials show that instead of a button.

### Changed
- **Hide "Install updates" while reboot pending**: On the *Patches available* card, rows with a pending reboot (`reboot_required = true`) now hide the **Install updates** button (showing `—`) and are excluded from the bulk **Install updates on all N** toolbar action. This eliminates operator confusion after running updates and prevents re-running apt-get upgrades against a box simply waiting to reboot.
- *Patches available* rows only offer **Reboot now** when the server's `reboot_required` flag is set, alongside a "reboot pending" marker. Previously every row had the button and clicking it faded the row as if the pending packages were gone — a reboot installs nothing, so the row reappeared on reload.
- **SpinupWP import freshness guard**: Guarded `upgrade_required` during the hourly SpinupWP import so a fresh (<24h) live SSH poll is not overwritten by SpinupWP's lagging mirror.


## [1.7.3] - 2026-09-18

### Added
- **LLAR Unlock Hub Domain configuration & in-app documentation**:
  - Added `unlock_hub_domain` setting to Companion White Labeling (defaulting to `clockworkwd.com`), allowing dynamic detection of the agency's primary hub domain in Clockwork Companion without requiring `define('CLOCKWORK_UNLOCK_HUB', true);` in `wp-config.php`.
  - Added Section 6 (**LLAR Unlock Hub & Emergency Access**) to the `/settings/companion` settings page with detailed documentation on remote HMAC-signed lockout clearing via `DELETE /wp-json/clockwork/v1/lockouts` and client site isolation rules.
  - Included `unlock_hub_domain` in the HMAC wire payload dispatched during fleet-wide branding sync.
- **Bundled plugin version updates**:
  - Clockwork Companion bumped to `1.38.1`.
  - Clockwork Renegade bumped to `1.0.3`.

## [1.7.2] - 2026-09-14

### Added
- **Fleet-wide domain ignore list for uptime probes**: Operators can configure wildcard patterns on Monitoring → Settings (e.g. `*.mystagingwebsite.com`) to skip matching sites from the probe runner, monitoring board, and issues down list so staging clones stop showing as DOWN. Matching sites drop off `/monitoring` KPIs and `/issues` nav badge counts while staying fully managed everywhere else.

## [1.7.1] - 2026-09-12

### Security
- **Standalone enroll no longer flashes Companion secrets** into old input or Alpine state; the create-site form also stops interpolating `old()` into JS quotes (`@js()` for domain).
- **Archive keys must belong to the site** before Control will mint a download URL, resolve a SHA-256 sidecar, proxy a download, or stage a restore (blocks cross-site Glacier IDOR).
- **DevLogin open redirect closed**: only same-origin paths starting with `/` are honoured; absolute URLs, `//host`, encoded `/%2f%2f…`, and backslash variants fall back to Companion settings.
- **Companion zip generation** returns a generic 500 instead of leaking builder exception text.

### Documentation
- Security model, Backup relay, Companion plugin, Sites fleet view, web routes, request lifecycle, local-dev, and APIs-we-call now document enroll secret handling, archive-key ownership, DevLogin redirect rules, and Companion public-HTTPS backup URL checks.

## [1.7.0] - 2026-09-12

### Added
- **PHP & WordPress runtime EOL tracking on Capacity**: Daily sync from endoflife.date (`clockwork:refresh-runtime-eol` at 05:10 UTC via `EndOfLifeClient`) caches lifecycle cycle definitions in `app_settings`. `RuntimeEolEvaluator` normalizes version strings and classifies site environments into `EOL`, `Security only`, or `Supported`. The Capacity page (`/capacity`) features a dedicated "Runtime EOL & Lifecycle" card with count pills, sortable domain breakdown, and support end-date visibility, with graceful stale-data fallback. Per-site tech stack widgets display quiet amber/red status pills.
- **CISA KEV (Known Exploited Vulnerabilities) active exploitation badge**: Synchronizes CISA's official catalog (`https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json`) daily at 03:20 UTC via `clockwork:refresh-cisa-kev` into `cisa_kev_entries`. Query-time match against installed plugin CVEs surfaces a prominent red `Actively exploited (CISA KEV)` badge in the `/issues` vulnerability modal and in operator vulnerability email reports (`SiteVulnerabilityReportMail`), highlighting in-the-wild exploitation risks.
- **WordPress.org closed / zombieware plugin detection**: Audits active plugins across fleet sites against official WordPress.org directory statuses (`plugin_directory_statuses`). Closed or removed plugins offer no updates and appear "up to date" on WordPress, but receive zero security patches. Weekly sync via `clockwork:refresh-closed-plugins` (Mondays at 03:30 UTC), matching via `ClosedPluginAuditor`, surfacing in the `/issues` dashboard with operator ignore capability (`IgnoredIssue::TYPE_PLUGIN_CLOSED`), and layout badge counting in `IssueCounter`.
- **Glacier backup restore for custom / unhosted sites**: Operators can restore historical off-site archives directly to standalone WordPress sites via Companion (v1.37.0+). Safe two-step stage and apply flow with strict domain confirmation, SHA-256 integrity verification against `.sha256.json` S3 sidecars or newest archive records, fail-closed maintenance mode, and prefix-scoped SQL import (`$wpdb->prefix`). Background orchestration via `clockwork:backup-restore` with full `action_logs` auditing.
- **Standalone Companion enroll**: `POST /sites` pairs via Connection Key or domain+secret, always as `custom` (no host API/SSH). Turns on uptime, live TLS, and daily Glacier backups (`backup_relay_enabled` + `backup_relay_frequency = daily`). Direct-to-S3 Glacier IR uses a stable daily key `archives/{domain}/{Y-m-d}.zip`; Backup Now writes `archives/{domain}/{Y-m-d_H-i-s}.zip`. Existing daily objects count as success (HMAC timeout after PUT). Last archive size and SHA-256 are stored on the site.
- **Per-site Glacier backups for unhosted sites**: Custom/standalone sites get a ManageWP-style Backups card (on/off, daily / twice-weekly / weekly, last/next, calendar, Backup Now). SpinupWP and Pressable keep host-native backups; this is only for sites we do not host.
- **Drop SpinupWP / Pressable sites from Clockwork**: Remove from monitoring archives the row and writes `site_ingest_exclusions` so `clockwork:import-spinupwp` / `clockwork:import-pressable` skip that domain (and host site id) instead of resurrecting it. Does not delete WordPress on the host or uninstall Companion.
- **Global Care Plans policy toggle & billing terminology elimination**: Added platform-level setting (`care_plans.enabled`) configurable in Settings → Fleet Policies and during Initial Setup review. When disabled, treats all fleet sites as covered for routine maintenance, nightly auto-updates, and automated security scans, while cleanly suppressing all "Care plan" / "No care plan" badges, banners, and contract cards across the entire platform. Decoupled care plan management from billing terminology across all controllers, views, and navigation tabs.

### Fixed
- **Closed-plugin detection classified every closed plugin as `not_found`**: WordPress.org serves both closed-plugin and missing-slug responses with HTTP 404; `PluginDirectoryClient` now classifies by response body (`error === 'closed'`, capturing the closure reason and `closed_date`) instead of status code. Transient fetch errors no longer overwrite any previously recorded definitive status, 404s are no longer retried, and `clockwork:refresh-closed-plugins` reports failure on a total outage.
- **Restore hardening (post-review)**: the staged panel now names the staged archive and apply verifies the archive key end-to-end (Control command and Companion both reject a mismatch); a real Discard endpoint clears restore state instead of leaving it cached for 2 hours; any apply-phase failure — including a poll timeout — now flags "maintenance left on" and the red banner renders on page load, not only inside the modal; the Restore modal prechecks SHA-256 availability and refuses archives with no hash on record; Backup Now and Restore now block each other per site; SHA-256 sidecars are written on all archive success paths, including recovery paths.
- **Runtime EOL freshness**: `runtime_eol.fetched_at` is only advanced when both endoflife.date products fetch successfully, so a partial failure no longer masks stale data; the Capacity EOL table now sorts EOL sites to the top by default.

### Documentation
- Corrected documentation errors introduced in the docs sweep: removed the nonexistent `clockwork:audit-fleet-admins` command/schedule from three pages (the fleet admin audit is computed at page load on `/security/admins`), fixed "Laravel 11" to Laravel 13 and PHP "8.3 supported" claims to match the actual `^8.4` requirement, corrected the restore presigned-URL lifetime to 24 hours, and added an "IAM requirements for restore" section (s3:GetObject on the archive prefix) to the Backup Relay guide.
- Documented PHP and WordPress runtime lifecycle tracking, Capacity dashboard integration, and endoflife.date API in Traffic + Capacity guide, API endpoints reference, and Scheduled Jobs reference.
- Documented CISA Known Exploited Vulnerabilities (KEV) daily catalog sync and active exploitation badges in Security Scans guide, API endpoints reference, and Scheduled Jobs reference.
- Documented WordPress.org closed plugin detection and REST API integration in Security Scans guide, API endpoints reference, and Scheduled Jobs reference.
- Documented custom site Glacier backup restore architecture (two-step stage/apply, fail-closed maintenance mode, copy-over limitation, sidecar verification) and REST API endpoints in the Backup Relay feature guide and API reference.
- Documented `CLOCKWORK_BACKUP_RELAY_ARCHIVE_PREFIX`, `CLOCKWORK_BACKUP_RELAY_DISK`, `CLOCKWORK_BACKUP_RELAY_FREQUENCY`, and `CLOCKWORK_BACKUP_RELAY_RETENTION_DAYS` in the Backup Relay feature guide and Environment Variables reference.

## [1.6.8] - 2026-09-12

### Fixed
- **GridPane `site_user` always resolved to the literal placeholder `'gridpane'` instead of the site's real system username**, breaking Companion installs and any other SSH-as-site-user operation (`mkdir: Permission denied` on the site's own directory) for effectively every GridPane-imported site. Root cause: `/site` rows only expose `system_user_id`, a foreign key into `/system-user` — never a literal `system_user`/`user` string — so the importer's fallback chain always bottomed out at the placeholder. `clockwork:import-gridpane` now fetches the fleet's system users once per run and resolves `site_user` by id; a site whose id can't be resolved (e.g. the owning user was deleted from GridPane) keeps its existing `site_user` on re-import instead of being clobbered back to the placeholder.
- `GridPaneClient::systemUsers()` didn't paginate, unlike `servers()`/`sites()` — silently returned only the first page (e.g. 10 of 151 users across 16 pages on a real fleet), which would have caused the id-lookup above to fail for most sites even after the resolution fix.

## [1.6.7] - 2026-09-11

### Added
- **threat_logs retention & monthly partitions**: Nightly prune (`clockwork:prune-threat-logs`, default 30 days, configurable on `/settings/ingest`) drops old raw nginx logs while preserving `site_traffic_daily` rollups. On MySQL, monthly RANGE partitions (`clockwork:rebuild-threat-logs-partitions` and background trigger on `/settings/ingest`) allow `DROP PARTITION` to instantaneously reclaim InnoDB disk space without downtime. Includes a safe database migration that automatically partitions fresh and small instances.
- **Per-site skip of the uptime body-length check** (`sites.uptime_skip_body_check`): Parked pages, JS-only SPA shells, and gated/private homepages that are legitimately near-empty on a logged-out GET can skip the tag-stripped length check. Critical error/fatal signatures and `uptime_require_keyword` still apply. Configured on the site Settings tab.
- **Client report work logs**: Operators can log billable hours on a site (`site_work_logs`). Hours in the report window appear as a Work log section on branded client reports.
- **Uptime white-screen / fatal detection**: The 5-minute homepage probe fails on blank bodies (< 50 visible chars) and common WordPress/PHP error signatures that still return HTTP 200. Optional per-site `uptime_require_keyword`.
- **Fleet WordPress admin audit**: `/security/admins` lists administrator-role users from Companion snapshots. Default `admin` logins are always flagged; other emails are flagged only after an approved-domain/email allowlist is saved. `/issues` chips sites that still have unacknowledged flags.
- **Cache purge**: Companion `POST /cache/flush` (capability `cache-flush`), plus Pressable edge/object cache and Cloudflare URL purge. Runs once per site when that site's update batch finishes, and from a Purge cache button on the site overview.

### Changed
- Archived superseded `plans/rdap-domain-expiration.md` and `plans/accidental-noindex-watchdog.md` under `plans/archive/`.

## [1.6.5] - 2026-09-10

### Added
- **Master Agency Brand Palette & Unified Color Picker**:
  - Centralized agency brand palette (`primary_color`, `accent_color`, `surface_color`, `brand_text_color`) in `/settings/companion` with one-click cascade across Companion (wp-admin), Client Reports, and Plugin Notification Email hubs.
  - Reusable `<x-color-picker>` Blade component supporting native color picker controls, uppercase hex inputs, preset swatch palettes, and live Alpine.js reactivity.
- **Companion wp-admin Header Parity & Two-Tone Contrast**:
  - Added dedicated `brand_text` (admin header bar title) separate from `menu_title` (left sidebar menu entry).
  - Dynamic two-tone contrast via `CompanionBrandingManager::deriveMediumTone()` (boosts lightness to 0.48–0.65 and saturation >= 0.50 in HSL) for interactive accents (`--cwk-primary`) while preserving dark header chrome (`--cwk-primary-dark`).
  - Derived soft pastel tint backgrounds via `deriveSoftColor()` (15% dark color blended with 85% white) for notification badges without color drift.
  - Added dedicated full-page preview endpoint (`GET /settings/companion/preview`) for live WordPress admin chrome inspection.
- **Server Tag Management Promotion**:
  - Promoted Server Tag management directly to the primary Dashboard (`/`) via the top header action button and an inline dashed filter pill (`+ Manage Tags`) in the tag filter row.

### Changed
- **Settings Information Architecture (5 Pillars)**:
  - Reorganized the Settings Hub into five structured operational pillars: **Overview**, **Agency Branding** (`/settings/companion`), **Fleet Policies**, **Integrations & Alerts**, and **System & Workspace**.
  - Contextual Tier 2 tools ribbon now automatically hides when viewing single-tool pillars like Agency Branding, removing redundant sub-navigation clutter.

### Security
- **Strict Brand Logo Validation & Storage Cleanup**:
  - Restricted brand logo uploads to safe raster image formats (`png, jpg, jpeg, webp` up to 2MB) and explicitly reject SVG uploads to mitigate stored script injection risks.
  - Automatically deletes orphaned logo files from public disk storage upon replacement, external URL override, or branding reset.
  - Hardened Alpine.js state initialization across branding and preview views with `@js()` escaping.


### Changed
- **Command Center navigation & user menu relocation**:
  - Relocated the user profile menu to the left sidebar rail footer in Command Center layout, removing the redundant top-right profile avatar on desktop viewports.
  - Upgraded the bottom-left sidebar rail footer into an interactive user card that opens an upward-oriented popover menu (Slack / Linear style) containing user identity, Account & Team, Settings Hub, dynamic module navigation items (Code Snippets, Clients, Client reports, Mattermost, SMS, Bill.com), and Sign out.
  - Retained the top-right user menu in Modern Studio layout and on mobile viewports when the left sidebar rail is inactive.

## [1.6.3] - 2026-09-10

### Fixed
- **Atomic self-updates & frontend asset compilation** ([#19](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/issues/19) — *Special thanks to @karenalenore!*):
  - Brackets update execution in maintenance mode (`php artisan down --retry=15 --refresh=15`) with guaranteed recovery in a `finally` block (`php artisan up`), preventing race conditions and HTTP 500 errors on concurrent user requests while files are updated.
  - Automatically runs `npm install` when dependencies change and compiles production assets via `npm run build` when frontend source files (`resources/css`, `resources/js`, `vite.config.js`, `package.json`, `package-lock.json`) are modified or when the asset manifest is missing.
  - Subprocess environments now explicitly include common Node, Volta, ASDF, and Bun binary search paths.
  - Updates automatically roll back working tree changes via `git reset --hard` if Composer, npm, or database migrations fail.
- **High-contrast theme illegibility & white-on-white blocks** ([#20](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/issues/20) — *Special thanks to @karenalenore!*):
  - Added global high-contrast theme overrides in `app.css` to invert hardcoded light backgrounds (`.bg-white`, `.bg-*-50`), form inputs, textareas, selects, and inline code blocks under `:root[data-theme="high-contrast"]`.
  - Replaced hardcoded `bg-white` and light blue background utilities with semantic surface variables (`bg-[var(--color-surface)]`, `bg-[var(--color-surface-alt)]`) and dark-mode compatible variants in service integration limits and setup wizard templates.
  - Included `[data-theme="midnight"]` in Tailwind `@custom-variant dark`.
- **Setup integration test status honesty & credential validation**:
  - Connection test failures in setup now honestly render error feedback instead of deceptively showing green success checkmarks when an API key fails authentication.
  - Correctly validates multi-field required credentials across all services before declaring a service ready.
  - Removed misleading "Get API Key" link from the Account Email field for Cloudways integration.

### Removed
- **Redundant Theme Mode selector**: Removed the legacy 4-button "Theme Mode" selector from the user profile dropdown and mobile navigation drawer in favor of the persistent one-click light/dark toggle button in the primary header toolbar.

## [1.6.2] - 2026-09-10

### Added
- **Outage fault attribution & SLA exemption**: Extended uptime incident tracking with root-cause fault classification (`provider`, `client_dns`, `domain_expired`, `third_party`, `client_requested`, `other`) and SLA exemption flags. Legitimate infrastructure failures count against contractual targets, while verified external blockers (e.g. client DNS modifications, expired domain registration, third-party API dependencies) are excused from SLA penalty.
- **SLA calculations & reporting**: `UptimeStatsCalculator` now preserves contractual uptime percentages by isolating excused outages from downtime totals. An interactive outage inspection modal allows one-click classification with audit notes.
- **Operations vs. Settings workspace split**: Reorganized administrative navigation into a dedicated **Operations** workspace (Capacity, Fleet Updates, Maintenance History, and Bulk Credentials) with subtab navigation, streamlining **Settings** into four clean configuration pillars (Configuration, Security & Scanning, Backups & Archival, System & Integrations).
- **Gravatar profile avatars**: Added Gravatar integration for user profiles with automatic uppercase initial fallbacks, secure `sha256` hashing, and `no-referrer` / `lazy` loading policies.
- **USWDS-style accessible tooltips**: Introduced a centralized floating singleton tooltip system modeled on the U.S. Web Design System, providing contextual guidance with accessible `aria-describedby` associations, directional positioning, and keyboard/focus management across status pills, action buttons, and operational metrics.

## [1.6.1] - 2026-09-09

### Fixed
- **Documentation staleness & metadata parity**: Refreshed metadata, frontmatter timestamps, and tracking across all 35 stale documentation pages to achieve 100% freshness and eliminate staleness warnings.
- **Documentation enhancements**: Documented the Dual-Layout Architecture, 3-tier status border tints, provider badges, and stale telemetry indicators in `features/dashboard.md`; documented the reactive solar theme toggle and typography font scaling in `reference/theme-system.md`; and documented the modernized layout offsets and interactive code copy in `internal/docs-site.md`.
- **Code style & strict typing compliance**: Fixed inline model reference in `tests/Feature/Console/PollServersTest.php` to satisfy Laravel Pint formatting rules.

## [1.6.0] - 2026-09-09

### Added
- **Unified Dual-Layout Architecture**: Seamless switching between **Command Center** (dense operations rail and live telemetric cards) and **Modern Studio** (human-centric, spacious card-forward layout with live search) directly from the top bar. Preferences are saved in `localStorage` with zero-flicker pre-render initialization (`data-layout-style`).
- **Reactive theme & dark mode system**: Complete dark mode, high-contrast, and system theme parity across all views, drawers, modals, and forms. Real-time solar/moon theme toggle with Alpine reactive store synchronization.
- **Typography font scaling**: Added accessible font scale controls (Compact, Standard, Comfortable) with dynamic UI scaling.
- **Three-tier semantic telemetry borders**: Restored intuitive status border styling and metric badge tiers on server cards and table rows: Yellow at ≥ 70% (Caution / Watch), Orange at ≥ 80% (Elevated pressure), and Red at ≥ 90% (Critical pressure).
- **Modernized Documentation & Runbooks**: Redesigned documentation center with responsive layout offsets, theme-aware typography, breadcrumbs navigation, section table-of-contents, and one-click code copy.
- **Cloud & control panel provider badges**: Native badges and dynamic actions for DigitalOcean, Hetzner, Vultr, Azure, GridPane, and SpinupWP.

### Changed
- **Optimized telemetry batching**: Batched stale telemetry queries via SQL `joinSub` in `DashboardController`, eliminating N+1 queries when loading fleet metric health and stale timestamps.
- **Polling cloud telemetry for staging & unmanaged servers**: Extended `PollServers` metrics collection to support staging and unmanaged servers on manual recheck.

### Fixed
- **Alpine shell init collision**: Unified Alpine.js layout and theme components into a single root `appChrome` store, preventing component lifecycle collisions that previously caused theme toggle freezing.
- **Command rail mobile viewport scoping**: Scoped Command Center sidebar rail display to desktop viewports (`min-width: 1024px`), preventing unscoped rail elements from breaking mobile navigation drawers.

## [1.5.6] - 2026-09-09

### Added
- **Fleet-wide background bulk actions**: Converted long-running synchronous operations into detached background tasks via `BackgroundArtisan` (uptime re-probes, SpinupWP/GridPane server imports, fleet metrics polling, WP DB credentials extraction over SSH, Companion branding sync, and security scan triggers). Resolves request timeouts across the fleet. Includes automatic cache lock cleanup upon process exit.
- **Code snippet execution cap**: Introduced a 15-site limit on live Code Snippet executions with UI enforcement to protect web requests from proxy timeouts.
- **Scheduler heartbeat & crontab liveness tracking**: Clockwork Control now monitors whether crontab is actively running `php artisan schedule:run`. An hourly heartbeat (`clockwork:scheduler-heartbeat`) records scheduler execution in `app_settings`. If crontab fails (e.g. machine sleep, disabled cron service, broken PHP symlink) and no heartbeat is recorded for > 2 hours, Clockwork flags a warning on `/issues`, `/monitoring`, `/monitoring/settings`, and in the layout issues counter badge. Includes runbook at `resources/docs/runbooks/scheduler-stuck.md`.
- **Durable self-update execution logging**: Self-updates now log structured events across every step (`system_update.*`) and persist execution results in `app_settings` (`updates.last_apply_result`). A persistent "Last Update Execution Log" panel on `/settings/updates` displays the outcome, timestamp, error details, and step checklist even if session flash notifications are cleared.

### Changed
- **Optimized bulk credential saving**: Bulk SSH password updates and credential feed imports now persist credentials immediately without blocking on synchronous SSH handshakes across the entire fleet; operators verify connectivity per-row.
- **Conditional Composer execution on self-update**: `SystemUpdateService` now diffs `composer.json` and `composer.lock` against the pre-pull commit. When dependencies have not changed, `composer install` is skipped entirely, speeding up point releases and avoiding unnecessary external toolchain invocations.
- **Dependency updates**: Upgraded Alpine.js (3.17.2), Tailwind CSS (4.3.3), Vite (8.2.2), FontAwesome Free (7.3.1), and GitHub Actions workflows.

### Fixed
- **Subprocess PATH resolution in PHP-FPM / Laravel Herd**: Enriched subprocess `PATH` in `SystemUpdateService` with Apple Silicon & Intel Homebrew paths (`/opt/homebrew/bin`, `/opt/homebrew/sbin`, `/usr/local/bin`, `/usr/local/sbin`), Laravel Herd directories (`~/.config/herd/bin`, `~/Library/Application Support/Herd/bin`), and global Composer vendor paths (`~/.composer/vendor/bin`). Resolves exit code 127 failures when applying updates via the web UI under PHP-FPM.
- **Automatic codebase rollback on update step failure**: If `composer install` or `php artisan migrate --force` fails during an update, Clockwork automatically rolls back the working copy using `git reset --hard $prePullCommit` and flushes caches (`optimize:clear`), preventing the application from being stranded on new code with missing dependencies or unapplied migrations.
- **Schema mismatch resilience on authenticated views**: Wrapped layout view composer queries in `AppServiceProvider` and issue calculation in `IssueCounter` with defensive exception handling and fallbacks. Unmigrated database schema or column lag no longer triggers an app-wide 500 White Screen of Death that swallows error notices.

### Removed
- **Wordfence Login Security 2FA migration tracking in Issues**: Retired the proprietary WFLS migration status and `twoFactorAtRisk` section from the `/issues` dashboard and global `IssueCounter` badge. Post-migration cleanup (deleting legacy WFLS plugin files) is handled via CLI (`clockwork:remove-wfls-plugin`) without triggering false "at risk" security alarms or inflating fleet issue counts.

## [1.5.5] - 2026-09-09

### Added
- **Universal maintenance mode detection & SLA protection**: Uptime monitoring now distinguishes deliberate maintenance (HTTP 503 with `Retry-After`, WordPress core/plugin maintenance body signatures, and server-side `.maintenance` / `maintenance.conf` / `grid-maintenance.html`) from hard server crashes.
- **Maintenance window alert suppression**: Scheduled maintenance suppresses critical outage notifications and on-call Twilio SMS pages, routing informational notices to chat instead.
- **SLA protection**: Time spent in scheduled maintenance is excluded from downtime accumulation, preventing routine updates from degrading rolling 24h, 7d, and 30d uptime statistics.
- **Stuck maintenance window tracking**: Added `Site::stuckInMaintenance()` monitoring to detect abandoned maintenance windows (> 2 hours), displaying them on `/issues` and in the layout badge.
- **Dynamic search on `/monitoring`**: Added real-time client-side search filtering to the fleet uptime monitoring dashboard.

## [1.5.4] - 2026-09-09

### Added
- **Admin vs. Operator role authorization**: Introduced `users.role` (`admin`, `operator`). Operators can run the fleet (servers, sites, SSH, Companion, fail2ban), while allowlist management, panel self-updates, database backup downloads, and Code Snippets mutations/execution are strictly restricted to administrators.
- **SSH metrics for Vultr servers**: Added single-shot SSH metrics collection (`vmstat`, `free`, `df`, `/proc/loadavg`) to `VultrCloudProvider::metrics()`. Vultr servers now report real-time health, live CPU, memory, and disk stats, and 24h sparklines on the fleet dashboard.
- **Configurable SSRF private host bypass**: Added `CLOCKWORK_ALLOW_PRIVATE_HOSTS` (`clockwork.security.allow_private_hosts`) to allow intranet, homelab, or local staging instances to probe private IP ranges.
- **SpinupWP sync button on empty server views**: When viewing a server with no sites mapped to it, an inline "Sync sites from SpinupWP" button now surfaces directly inside the empty state.

### Changed
- **Hourly SpinupWP inventory sync**: Increased SpinupWP import schedule from once daily (`03:30`) to hourly (`hourlyAt(30)`), followed by `clockwork:find-orphan-sites` at `:35`. New servers, newly provisioned sites, and site moves between servers are now automatically detected throughout the day rather than waiting up to 24 hours.
- **Immediate session invalidation on revoke and password change**: `User::invalidateSessions()` cycles `remember_token` and deletes database session records. `EnsureUserIsActive` middleware terminates revoked users on their next web request.
- **OAuth security hardening**: Google OAuth now enforces the `hd` (hosted domain) claim on callback. Microsoft Entra ID now requires a pinned tenant ID in production (rejecting `common`/`organizations`/`consumers`). Added `throttle:10,1` on OAuth redirect/callback routes.
- **Dev-login loopback protection**: `/dev-login` rejects reverse-proxy forwarded headers (`X-Forwarded-For`, `X-Forwarded-Host`) and verifies direct connection IPs.

### Fixed
- **GridPane `wp-config.php` path resolution**: Probes both the docroot and parent directory, resolving DB credentials extraction for GridPane sites storing `wp-config.php` above `htdocs/`. (Contributed by [@karenalenore](https://github.com/karenalenore) in [#3](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/pull/3)).
- **Installer exception disclosure**: Database connection and migration errors now log full exception details internally while displaying sanitized error messages in the wizard.
- **Companion branding logo upload**: Blocked SVG uploads to prevent stored script execution on the public disk.
- **Last-admin self-demotion guard**: Prevented administrators from accidentally demoting their own account or the sole active administrator to operator.

## [1.5.3] - 2026-09-08

### Added
- **OAuth 2.0 redirect URI helper**: Added Authorized Redirect URI display box with 1-click clipboard copy (`/auth/{provider}/callback`) to Google, GitHub, and Microsoft integration modals and settings pages.
- **Context-aware integration settings & navigation**: Settings buttons on `/settings/integrations` and modal headers on `/setup` now display tailored labels and icons based on real service type (`API Limits & Docs`, `OAuth Setup & Keys`, `Webhook Settings`).

### Changed
- **Audit module rate limits and integration types**: Classified all 24 registered services into real architectural types (APIs, webhooks, OAuth SSO). Stripped fake vendor rate limits (60–100 req/min), fake quota reset headers (`X-RateLimit-Limit`), and fleet polling projections from outbound webhooks (`slack`, `mattermost`, `client_slack`) and OAuth SSO providers (`auth_google`, `auth_github`, `auth_microsoft`).
- **Contextual credentials presentation**: Modals and settings cards for public scanner services without credentials (such as Sucuri SiteCheck) now display "Service Access & Authentication — Zero credentials required • Public access" instead of a confusing empty `.env` credentials box.

### Fixed
- **Contact Form Testing integration modal**: Removed `contact-forms` from `ServiceRateLimitRegistry` so this first-party synthetic test runner no longer renders an erroneous gear button, empty API credentials card, or operator pacing sliders on `/setup`.
- **Setup checklist Backup Relay auto-detection**: Fixed Backup Relay setup checklist card to auto-detect S3 bucket configuration and sites in use on `/setup`.
- **Module navigation bar and resolver memoization**: Fixed disabled module items appearing in the global navigation bar and resolved premature `ModuleStateResolver` memoization issues.

## [1.5.2] - 2026-09-08

### Added
- **Vultr cloud instance discovery & sync**: Added real-time discovery of cloud VPS instances via Vultr API v2 on `/settings/integrations/vultr/limits` and Setup Checklist modal. Displays plan, specs (vCPUs, RAM, disk, region, tags), and real-time IP linking to local servers. Includes hosting architecture guide and one-click actions: "Sync from SpinupWP/GridPane", "Import as Standalone Server", and "Reconcile Hardware Specs".

### Changed
- **Promoted GridPane and Vultr to Verified in Production**: Marked both modules as `STATUS_VERIFIED` in their service providers, removing the yellow beaker icon and "Looking for testers" banner across the control panel and website.

### Fixed
- Fixed `clockwork:import-gridpane` silently failing to pull a complete fleet on accounts with many paginated pages of sites/servers: the pagination loop slept a hardcoded 150ms between pages regardless of the operator's configured `services.gridpane.delay_ms`, well above GridPane's documented 1-2 requests/second limit, and a single page failing after retries discarded every page already fetched (the whole import aborted with nothing saved). Paging now honors the configured delay via the same per-request gate used elsewhere, and a page that ultimately fails after already accumulating results now returns what was fetched with a console warning instead of throwing everything away — re-running the (idempotent) import picks up the rest. (Contributed by [@karenalenore](https://github.com/karenalenore) in [#2](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/pull/2))
- Confirmed against a real fleet that GridPane throttles considerably tighter than its own docs claim: even a 600ms delay with 2 retries still hit `429 Beep, Beep, you're going too fast...` mid-pagination. Default delay bumped to 1500ms and default retries to 3 (both still operator-overridable via `services.gridpane.delay_ms`/`retry_attempts`). (Contributed by [@karenalenore](https://github.com/karenalenore) in [#2](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/pull/2))
- Root-caused the remaining truncation: GridPane enforces a separate, tighter per-endpoint rate budget (`X-RateLimit-Endpoint-Limit`) on top of its account-wide one — a `/site` listing page costs 2 units against a budget of 12, so only ~6 pages clear before a 429 regardless of delay/retry tuning. On a 429 it reports the real cooldown via `Retry-After-Endpoint` (observed ~27s) and `X-RateLimit-Endpoint-Reset`, not the generic `Retry-After` header our backoff was checking (which GridPane never sends) — so every retry fell through to a 5s fallback that wasn't remotely long enough and kept retrying into the same still-exhausted window. Backoff now reads the correct header (falling back to the reset timestamp, then a 5s last resort). Verified against the real fleet: a full import now completes in one run with no partial warning (132 sites, up from the 30 the old backoff was stuck at). (Contributed by [@karenalenore](https://github.com/karenalenore) in [#2](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/pull/2))

## [1.5.1] - 2026-09-08

### Fixed
- Restored a "Revoked" count tile to the `/settings/users` roll-up stats — it was swapped out for a "Password Ready" tile when local email/password auth shipped in v1.2.3, leaving revoked status visible only per-row. Added back as a 5th tile alongside the others rather than displacing anything.

## [1.5.0] - 2026-09-08

### Added
- **Backup relay offsite archive browsing**: `/settings/backup-relay` site rows are now expandable, showing the actual S3 Glacier snapshots for that site (type, size, archived-at, direct download link) instead of just a last-run timestamp. Backed by a new `BackupArchiveEnumerator` service and two new routes (`settings.backup-relay.archives`, `settings.backup-relay.download`).
- Both Companion backup-report push commands (`clockwork:pressable-backups-report`, `clockwork:push-companion-backups`) now attach real presigned S3 download links to the offsite-archive block on a site's client-facing wp-admin backups page, when no external-agent manifest entry already covers it.

### Fixed
- Offsite archive listings were showing every S3 object as **0 B** with no timestamp, and occasionally failing with `AccessDenied`: the code was calling `$disk->size()`/`$disk->lastModified()` per object (each a `HeadObject` call needing `s3:GetObject`, which the monitoring IAM user doesn't have). Switched to reading size/timestamp directly off the `ListObjectsV2` listing already fetched for enumeration, which needs only `s3:ListBucket`.
- Offsite archive links pushed to a client's Companion wp-admin page could silently fall back to an operator-only Clockwork Control login route if the disk wasn't S3-backed, handing the client a dead end. That enrichment is now skipped entirely (rather than emitting a broken link) when a real presigned S3 URL can't be minted.
- `offsite_archive.download_expires_at` in the Companion payload was hardcoded to `null` in this new fallback path — now reflects the real ~24h presigned-URL expiry.
- Cleared all 32 pages the docs staleness checker had flagged, correcting content that had drifted out of date (the White Labeling hub, the settings-nav reorder, local email/password auth, the new backup relay archive browsing, and several smaller undocumented additions found along the way: the visual fleet grid + automated site screenshots, the "provider missing" removal banner, and telemetry now being on by default) and re-verifying the rest before bumping their `updated:` date.

## [1.4.0] - 2026-09-08

### Added
- **White Labeling hub** (`/settings/companion`, renamed from "Companion" in navigation and page headers): consolidates all client-facing branding into one 3-tab hub — WordPress Companion mu-plugin branding (agency identity, plugin metadata, wp-admin menu, logo, live preview), Client Reports branding (brand color, accent strip color, 5 palette presets, custom SLA/footer text, live report preview), and Plugin Notification Email branding (header/accent colors, badge text, custom care-plan note, logo toggle, test-email dispatch, live email preview).
- **Persistent two-tier settings navigation**: the 5-pillar top-level menu (Overview, Fleet & Branding, Integrations & Alerts, Operations & Tools, System & Workspace) now stays visible across every settings and operations page — previously it disappeared the moment you drilled into a specific tool. A contextual "tools" ribbon renders below it for the active pillar.
- **7-day fleet uptime figure** on `/monitoring`, alongside the existing 30-day average.

### Changed
- Removed Midnight theme mode in favor of a 4-option grid (Light, Dark, High Contrast, Auto); existing Midnight cookies/preferences fall back to Dark automatically.
- Fixed dark-mode bleed: an explicit Light selection could still pick up `dark:` Tailwind classes from the OS's `prefers-color-scheme`, now scoped strictly to the app's own theme state.
- Settings navigation now sits above each page's header instead of below it, removing layout jump as header height varies between pages; the contextual tools ribbon is now a contained, elevated pill bar matching the rest of the settings hub's styling.
- Module directory and integrations pages decluttered — capability badges moved from the directory cards to each integration's Configure page.

### Fixed
- Reports brand palette colors (primary/accent) were saved by the new White Labeling settings but never rendered anywhere in the generated report — fixed, with a regression test.
- `/capacity`, `/maintenance-history`, `/operations/server-updates`, and the bulk SSH credentials page were missing the settings navigation entirely, despite already being wired into it as "Operations & Tools" destinations.
- CI was failing on two installer-wizard tests that require a real MySQL server, which the CI runner doesn't provide — excluded from CI (they still run normally against a local MySQL server), matching the existing pattern for the one test that needs live Twilio API access.

## [1.3.1] - 2026-09-08

### Fixed
- **Orphan sites falsely flagged for GridPane, Cloudways, and other non-SpinupWP-managed sites.** Orphan detection (`/issues`, the fleet issue-count badge, and `clockwork:find-orphan-sites`) queried `spinupwp_id IS NULL` without scoping to SpinupWP-managed sites, so every site on a different provider — which naturally never has a `spinupwp_id` — was flagged as a SpinupWP site whose linkage was lost. Orphan detection is now scoped strictly to `hosting_provider = spinupwp`, and gracefully skips the SpinupWP API lookup entirely (instead of crashing) when no SpinupWP token is configured.
- **"Recheck SSL" crashed with a 422 on any non-SpinupWP site.** The button unconditionally called the SpinupWP-only cert refresher; it now uses a live TLS probe (the same one the scheduled SSL checker already uses) for hosting providers with no per-site cert API.
- **Companion "Push update" showed a confusing "site has no SpinupWP id" error on non-SpinupWP sites.** The backups leg now reports a clean skip instead of an error for hosts that don't use SpinupWP backup reporting.
- **Daily apt-update polling silently skipped every non-SpinupWP server for up to a week.** `upgrade_required` is only ever set by the SpinupWP import mirror, so GridPane/Hetzner/custom-VPS servers never tripped the daily poll and were only checked by the weekly full-fleet sweep. The daily run now always includes non-SpinupWP-managed servers too.
- **Adding a server manually always attempted a SpinupWP refresh**, even on fleets with no SpinupWP account, wasting a request and showing a misleading flash message. It now only runs when SpinupWP is actually configured, and still polls the new server immediately either way so its status classifies without delay.
- **WordPress core-checksum verification and plugin detection guessed the wrong on-disk path on non-SpinupWP servers.** Both fell back to SpinupWP's `/sites/{domain}/files` convention whenever `wp_path` wasn't recorded. Path resolution is now provider-aware (SpinupWP, GridPane conventions) and skips cleanly — rather than guessing wrong — for a provider with no known layout.
- **`hosting_provider` silently defaulted to `spinupwp`** for any site created without specifying it, which is exactly what fed the orphan false-positive bug above. Every site-creation path now sets it explicitly, and the column no longer has a default — a future path that forgets it fails loudly instead of silently mislabeling the site.
- Updated empty-state and description copy across the dashboard, issues page, WordPress plugins settings, and server Updates tab that assumed SpinupWP was the only hosting provider.

## [1.3.0] - 2026-09-08

### Added
- **ManageWP-Style Site Command Center Overview**: Reimagined the single-site Overview tab into a comprehensive 3-column command center widget grid displaying Updates, Uptime, Performance, Backups, Traffic Analytics, Notes, Security & Integrity (with SSL health), SEO Health, and Form Activity.
- **Draggable & Reorderable Dashboard Cards**: Operators can customize their Command Center layout on a per-site basis via intuitive HTML5 drag-and-drop with optimistic updates, persistence to database, DOM rollback on error, and a one-click reset to default layout.
- **Visual Fleet Grid View & Automated Screenshots**: Added a toggleable card grid view to the fleet-wide `/sites` directory featuring 16:10 website preview thumbnails, health accent strips, status badges, and client-side live search. Powered by an automated background screenshot capture engine using Automattic mShots, caching to public storage on site creation and scheduled daily.
- **Compact Site Settings Redesign**: Overhauled `/sites/{site}?tab=settings` from stacked, full-width forms into clean 3-column card modules matching the Command Center aesthetic.
- **Per-Site Notes**: Added a dedicated scratchpad/notes module per site for operator documentation, internal credentials references, and staging notes.
- **Client Reports Templates & Scheduling**: Pre-built client report templates, schedule frequency configuration, and automated report generation pipeline.

### Fixed
- **Uptime calculation**: `computeUptimePercentage()` delegates to canonical `UptimeStatsCalculator` to accurately track downtime intervals across paired events and active outages instead of defaulting to a flat 300s.
- **Updates widget fallbacks**: Displays accurate plugin and theme update counts from Companion snapshots when available, and gracefully falls back to hosting provider update flags (`wp_plugin_updates`, `wp_theme_updates`) when Companion is not snapshotted.
- **Layout persistence error handling**: Catches non-2xx responses (including 419 CSRF expiry and validation errors), rolls back DOM card order, and surfaces a clear error toast.
- **Automattic mShots placeholder filtering**: Detects and rejects mShots "still generating" placeholder images and redirects to prevent caching blank/placeholder previews.
- **Concurrent screenshot captures**: Scheduled screenshot capture command now dispatches background queue jobs across workers rather than executing blocking sequential HTTP requests.

## [1.2.3] - 2026-09-07

### Added
- **Local email/password authentication**, always available alongside the existing modular OAuth providers (Google, GitHub, Microsoft). Google OAuth was previously a mandatory blocker in the web installer — an operator without a Google Cloud Console project, OAuth Consent Screen, and redirect URI already configured couldn't get past Step 5, and `/login` had no fallback at all if no OAuth provider was configured, leaving them completely locked out of the app they'd just installed. The installer's Google step now has a "Skip for now" option, and the admin-account step only requires a password when Google was actually skipped; `/login` always shows the local sign-in form, with OAuth buttons appended below a divider only when at least one provider is actually configured.
- `php artisan clockwork:set-password <email>` — CLI password recovery/reset (masked prompt or `--password=`), and `clockwork:add-user` gains a matching `--password=` option.
- `/settings/users` can set an initial password when adding a teammate, and reset any existing operator's password via a modal.

## [1.2.2] - 2026-09-07

### Fixed
- **Sites page and dashboard no longer show hosting panels you don't use.** The `/sites` provider tabs, filter, and counts, and the main dashboard's fleet-wide refresh button, hardcoded SpinupWP/Pressable as the only possible options — an operator running e.g. GridPane + Vultr saw tabs and refresh actions for panels they'd never enabled. Both now derive from whichever hosting-provider modules are actually enabled, and work with any of the 6 hosting-provider modules (SpinupWP, Pressable, WP Engine, Kinsta, Cloudways, GridPane) without hardcoding a specific set.
- Fixed the server detail page always showing "Refresh from SpinupWP" and posting to the SpinupWP import even on a GridPane-managed server; it now shows whichever panel actually owns that server's fleet inventory.
- Fixed SSH test failures (single-server, bulk, and paste-and-import credential updates) always flashing with success/green styling regardless of outcome — failures now flash as an error.
- Fixed a stale `CLOCKWORK_VERSION` left in a real `.env` file silently overriding the actual installed version shown on `/settings/updates`, even after a successful update. The installed version now always comes from the code itself, never from `.env`.
- Fixed self-update failing under `php artisan serve` (which strips `HOME`/`COMPOSER_HOME` from its subprocesses), leaving `composer install` with no home directory to write its cache/config to.
- Fixed a pre-existing test (`SetupControllerTest`) that asserted against a string that never appears on the page, silently masking a real gap in Step 2's service-enablement filtering.

## [1.2.1] - 2026-09-07

### Fixed
- Fixed a redirect loop trapping fresh installs at `/setup`: completing setup only ever saved credentials, never actually imported a fleet, so an operator with zero servers/sites would get bounced straight back to `/setup` by the dashboard's fresh-install gate the instant setup finished. Setup now runs the relevant fleet-source import (SpinupWP, Pressable, GridPane) automatically before redirecting, and falls back to the manual "Add a server" page instead of the gate if the fleet is still empty afterward.

## [1.2.0] - 2026-09-07

### Added
- **Comment Moderation module** (`modules/CommentModeration`): browse, filter, and moderate WordPress comments (approve, hold, spam, trash, delete) via the Companion plugin, plus a weekly scheduled bulk cleanup of old spam/trash.
- **Code Snippets module** (`modules/CodeSnippets`): sandboxed PHP execution workbench with preset and custom snippets, runnable across one or more sites at once.
- **Site Maintenance module** (`modules/SiteMaintenance`): toggle WordPress maintenance mode on/off without SSH access, with a custom headline and message.
- **Client Management module** (`modules/ClientManagement`): a client directory with per-client site assignment, feeding the existing Client Reports module.
- **Client Reports module** (`modules/ClientReports`): automated executive client reporting — updates, uptime, security, backups, performance, and forms into white-labeled reports.
- **Settings Hub** (`/settings`): a centralized 4-quadrant operations overview (Configuration, Integrations, Operations, System) with live tool search, plus a unified secondary tab navigation across settings pages.
- **Ignore/suppress SEO indexability alerts** (`/issues`): operators can mark a known-intentional noindex (an internal intranet, a volunteer portal, etc.) as reviewed instead of it permanently sitting in the active issues list, with an Active/Ignored tab toggle and a reason-capturing modal.
- Real-time search filtering on the Module Directory page.
- **Remove-server action surfaced automatically**: when a poll confirms a server's provider_id no longer exists at its cloud provider (DigitalOcean, Hetzner, etc.), the server's detail page now shows a banner with a one-click "Remove from Clockwork" action (still typed-name-confirmed and cascade-deleting), regardless of which tab is open. Previously this required knowing the Settings tab had a delete button at all. Self-clears if the next poll succeeds, so a transient API hiccup never falsely flags a live server.

### Changed
- **Anonymous usage telemetry is now on by default** (previously opt-in/off by default), still a one-click opt-out in Settings or via `CLOCKWORK_TELEMETRY_ENABLED=false`. The payload now sends exact site and server counts (previously bucketed only — buckets are retained alongside the exact counts for backwards compatibility) plus a per-module breakdown of servers and sites. Never domains, IPs, emails, or database contents.
- Maintenance page redesigned with roll-up stat tiles, a per-module server/site breakdown table, and a copyable JSON payload inspector; database size now displays in GB above 1,024 MB.
- Card background lightened from pure white to `#f9f9f9` in light mode (dark mode unaffected).
- Removed the "Expand / Collapse all" bulk toggle from the docs sidebar.
- Client Reports navigation icon standardized to `fa-solid fa-file-lines`.
- **Main navigation decluttered**: Code Snippets and Clients moved from top-level nav pills into the gear/Settings menu (both now contribute via the same module-nav-item mechanism Client Reports already used).

### Fixed
- Increased the PHP execution timeout for the security-scan endpoint.
- Restored six `ClockworkCompanionClient` methods (`comments()`, `moderateComments()`, `cleanupComments()`, `maintenanceMode()`, `setMaintenanceMode()`, `executeCodeSnippet()`) that were dropped during the modularization refactor above, which had left Comment Moderation, Code Snippets, and Site Maintenance non-functional.
- Fixed missing Composer autoload registration for the four new modules — their classes could not be loaded outside of static analysis.
- Fixed a route-name collision at `/settings/modules` that made the pre-existing Module Directory page unreachable; module enable/disable now correctly surfaces all bundled modules at `/setup/modules`.

## [1.1.0] - 2026-09-05

### Added
- **Web-based installer (`/install`)**: guided setup wizard covering the pre-auth bootstrap gap — live database connection test, `APP_KEY`/app-identity generation, mail and Google OAuth setup, first-admin-user provisioning, and optional hosting-provider quick-connect — replacing manual CLI-only setup steps.
- **Theming system**: Light/Dark/Midnight/High Contrast color schemes via a `[data-theme]` attribute and CSS custom-property overrides, persisted per-user with a FOUC-prevention script, plus ECharts chart theming.
- **Backup relay, generalized**: new `HostingProvider::CAP_BACKUP_RELAY` capability + adapter contract so backup archival is no longer Pressable-only; a default in-repo queued-job archival mode (`modules/BackupRelay`) needs no external infrastructure, with a schema-versioned bridge keeping the existing external-agent droplet working unmodified.
- **Release process**: `CHANGELOG.md`, `RELEASING.md`, and a tag-triggered GitHub Actions release workflow, wiring into the previously-unused self-update system (`SystemUpdateService` / `/settings/updates`).
- **Limit Login Attempts Reloaded (LLAR) Module (`modules/Llar`)**: Extracted LLAR into a dedicated security module with automated wp-cli provisioning, lockout log ingestion, and runtime module state gating.
- **Companion White-Labeling & Branding (`/settings/companion`)**: Custom agency plugin name, description, author name, URL, and brand logo upload (`/storage/companion/logo.png`).
- **Companion Live Interactive Preview (`/settings/companion/preview`)**: Full-screen modal and dual-tab preview simulating WordPress wp-admin plugin cards and backup admin screens in real-time.
- **Conditional Traffic Report Gating**: Companion automatically hides traffic metrics when SSH or traffic stats are unavailable on hosting providers like SpinupWP.
- **Self-Update Center (`/settings/updates`)**: Operator-triggered updater pipeline with preflight checks (`git status`), `git pull`, migrations, and cache clearing.
- **Provider API Tunables**: Configurable base URLs, timeouts, and view-only flags across cloud providers and hosting integrations.
- **Instant Live Search**: Real-time filtering across sites, fail2ban review queues, active bans, and contact forms.

### Changed
- **Fleet WordPress Plugins Redesign (`/settings/wordpress-plugins`)**:
  - Removed outdated Core, Themes, and Plugins update columns and metric tiles to focus strictly on agent deployment.
  - Elevated the Clockwork Companion plugin with prominent status badges (`Installed vX.Y.Z` vs `Missing`) and dedicated install CTAs.
  - Added quick filter tabs (`All Sites`, `Missing Companion`, `Companion Installed`, `Missing LLAR`).
  - Added real-time domain and server search filter.
  - Scoped query to `Site::hostMonitored()` to audit all monitored fleet sites including managed hosts.
- **Main Navigation Menu**: Removed Docs pill from top navigation bar; documentation remains accessible in the Settings (gear) menu under "Help & Community" and in the footer.
- **Weird Stats page**: removed the hour-of-day attack histogram panel.
- **Docs viewer**: sidebar, search, and rendering improvements (`DocsController`/`DocsManifest`/`MarkdownRenderer`).

### Fixed
- Staging-tagged servers can now queue OS-level system updates — previously blocked entirely, sitting "queued" forever since the drainer never processed staging-tagged servers.
- Fixed a test-suite-polluting `putenv()` leak in the installer's env writer (`APP_ENV` wasn't on the test-protection allowlist) that broke CSRF handling for unrelated tests when run in the same process.
- Fixed the backup-relay default mode (`external_agent`) contradicting its own documentation, which already claimed `in_repo` was default.
- Fixed missing server-side re-verification on `/install/unlock` (could permanently seal the installer against an unconfigured app), an exception-message leak on `/install/*` routes, and a silently-swallowed migration failure during install.
- Fixed broken CSS variable references (`--color-primary-300/-50/-950`, none defined) and leftover non-theme-aware `dark:` classes in the WordPress plugins view.
- Fixed double-escaped ampersand in Companion settings header (`&amp;` -> `&`).
- Fixed PHPStan type assertions in `SitesController::pushCompanionData`.
- Fixed code style formatting across provider clients.

### Security
- Documented physical/host security posture (desktop vs. laptop, public-IP exposure) and cross-provider SSH credential scope in the security model — see [Architecture → Security model](resources/docs/architecture/security-model.md).

## [1.0.0] - Baseline (never formally tagged)

This is the original feature set the app shipped with before formal release tracking (this
CHANGELOG, tagged GitHub Releases) began. `CLOCKWORK_VERSION`/`config/clockwork.php` have defaulted
to `1.0.0` since the fresh-history migration, but no `v1.0.0` git tag or GitHub Release was ever
actually cut. Per [RELEASING.md](./RELEASING.md), the first real tagged release should be `1.1.0`
(or later) once the `Unreleased` batch above is ready to ship — not `1.0.0`, since that would claim
a release happened on a date it didn't.

### Added
- Initial self-hosted release of Clockwork Control.
- Fleet health monitoring, uptime tracking, and SSL certificate management.
- Multi-provider integrations: DigitalOcean, Hetzner, Vultr, Linode, Azure, SpinupWP, Pressable, Cloudways, GridPane, WPEngine, Kinsta.
- Security scan suite: Sucuri SiteCheck and core checksum verification.
- Contact form synthetic deliverability monitoring and alerting.
- Notifications dispatch to Slack, Mattermost, and Twilio SMS.
