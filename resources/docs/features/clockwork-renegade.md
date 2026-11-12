---
title: Clockwork Renegade (Open-Source Plugin)
section: Features
order: 94
updated: 2026-11-12
author: Aaron Reimann
tags: [renegade, companion, wordpress, wporg, plugins, enrollment, gpl]
tracks: [app/Models/Site.php, app/Services/Companion/ClockworkCompanionClient.php, app/Services/Companion/CompanionTarballBuilder.php, app/Http/Controllers/CompanionDownloadController.php, app/Http/Controllers/SitesController.php, resources/views/dashboard/site/header.blade.php, resources/views/dashboard/sites.blade.php, tests/Feature/Sites/EnrollmentVariantDetectionTest.php, tests/Feature/SiteOverviewDashboardTest.php, tests/Feature/Models/SiteRelationshipsAndCastsTest.php]
---

**Clockwork Renegade** is the open-source, GPL-2.0-or-later edition of the Clockwork Companion plugin, written to WordPress.org plugin-directory guidelines.

Companion is pushed to sites by Control (SSH tarball, or a verified release zip). Renegade is the one a site owner installs themselves and then pairs with Control using a Connection Key. Its releases are published as **GitHub Releases**; the plugin header's `Update URI` points there and its built-in self-updater feeds the normal WordPress updater from them (turn it off with `CLOCKWORK_RENEGADE_DISABLE_SELF_UPDATE`).

---

## Key Differences: Renegade vs Companion

| Feature | Private Companion (`companion`) | Clockwork Renegade (`renegade`) |
|---|---|---|
| **Distribution** | Pushed by Control as a regular plugin (SSH tarball or release zip) | Installed by the site owner; releases on GitHub |
| **License** | Proprietary / Internal | GPL-2.0-or-later |
| **REST Namespace** | `/wp-json/clockwork/v1/` | `/wp-json/clockwork-renegade/v1/` |
| **Route Prefix & Nonce** | `clockwork_` | `clockwork_renegade_` |
| **Arbitrary Remote Code (`eval`)** | Supported (`CodeSnippetRoute.php` for internal rescue operations) | **Completely Removed** (Strict WordPress.org Guideline compliance; zero `eval()` on remote payloads) |
| **Plugin Updates** | Pushed by Control, or self-update from GitHub Releases | Self-update from GitHub Releases through the core updater (sha256-verified when the release publishes a `.zip.sha256`) |
| **Pairing UI** | Clockwork → Connection (top-level **Clockwork** menu; agency users only) | Clockwork → Connection (`admin.php?page=clockwork-connection`) |
| **Login lockouts** | Gatekeeper | Gatekeeper (same option/table names; trusted proxies via `CLOCKWORK_RENEGADE_TRUSTED_PROXIES`) |
| **Update Exceptions & Transparency** | `/wp-json/clockwork/v1/update-exceptions` (`wp_options['clockwork_update_exceptions']`) | `/wp-json/clockwork-renegade/v1/update-exceptions` (identical option storage & wp-admin Update coverage submenu) |

---

## WordPress.org Guideline Compliance

Clockwork Renegade adheres to all WordPress.org plugin review requirements:

1. **Zero Remote Execution (Guideline 6 & Security Rules)**:
   - The private Companion `CodeSnippetRoute` (which allows executing arbitrary PHP code via remote REST call) is completely omitted from Clockwork Renegade.
   - Guarded by automated `DriftGuardTest` asserting that no `eval()` calls exist anywhere in the codebase.
2. **Affirmative Consent & 3rd-Party Service Disclosures (Guideline 6 & 7)**:
   - Full service terms, privacy policy links, and data handling explanations are documented in both `readme.txt` and `src/Admin/Pages/ConnectionPage.php`.
   - The plugin does not connect to Clockwork Control until the site administrator explicitly copies the Connection Key and connects their dashboard.
3. **Updates**:
   - Updates go through WordPress core's normal updater, sourced from the latest published GitHub Release (`update_plugins_github.com`). The package must be a `github.com/.../releases/download/` asset and is checked against the release's sha256 when one is published. `CLOCKWORK_RENEGADE_DISABLE_SELF_UPDATE` turns it off.
4. **Clean Uninstallation (Guideline 9)**:
   - `uninstall.php` removes the plugin's options, transients and tables — **except** data Clockwork Companion shares under the same names (Gatekeeper lockout table and policy, 2FA user meta, update exceptions, white-label options, the hourly resource table) while Companion is installed on the site, active or not.
5. **Core Privacy Policy Guide**:
   - Integrates with WordPress core's `wp_add_privacy_policy_content()` to provide suggested privacy policy text for site administrators.

---

## 256-Bit Cryptographic Connection Key & Pairing

Communication between Clockwork Control and a WordPress site requires explicit administrator enrollment via a **256-bit cryptographic Connection Key**:

- **Entropy & Generation**: Generated via PHP's cryptographically secure pseudo-random number generator (`random_bytes(32)`), producing a 256-bit (32-byte) secret encoded as a 64-character hex string.
- **Connection Key Format**: A base64-encoded JSON envelope containing the site URL, the 256-bit shared secret, and the variant tag:
  ```json
  {
    "url": "https://client-site.com",
    "secret": "d4f3a8b2... (256-bit hex secret)",
    "variant": "renegade"
  }
  ```
- **Admin Location**: Displayed in WordPress under **Clockwork → Connection** (`admin.php?page=clockwork-connection`), featuring a 1-click clipboard copy button, connection status badge (`Active & Monitored` vs `Unlinked`), and manual credential reveals.
- **Affirmative Consent (WordPress.org Guideline 7)**: Zero network calls, background pings, or data transmissions occur upon plugin activation. Communication begins solely when an authorized site administrator copies the Connection Key and submits it in Clockwork Control's **Sites → + Add Site** modal.
- **Optional Constant Pinning**: For hardened production sites, operators can define `CLOCKWORK_RENEGADE_SECRET` in `wp-config.php`, isolating the 256-bit secret from `wp_options` and database backups.

---

## Clockwork Control Integration

Clockwork Control seamlessly supports both Companion variants through dynamic route negotiation and configuration.

### Data Model

The `sites` table includes a `companion_variant` column:
- Default: `'companion'`
- Renegade: `'renegade'`
- Model helpers on `App\Models\Site`:
  - `isRenegade(): bool`
  - `isClassicCompanion(): bool`
  - `pluginOnlyHostLabel(): string` — **Renegade Only** or **Companion Only**, used as the host pill on `/sites` and the site header for custom (no-server) sites.

### Dynamic REST Client & HMAC Signing

`App\Services\Companion\ClockworkCompanionClient` automatically computes URLs and HMAC signatures based on the site's `companion_variant`:
- Uses `ClockworkCompanionClient::routeNamespace()` (`clockwork-renegade/v1` vs `clockwork/v1`).
- HMAC-SHA256 signatures are computed using the matching route URI string:
  ```
  METHOD + "\n" + "/wp-json/" + routeNamespace + route + "\n" + timestamp + "\n" + body
  ```
- Retries replace the signature headers with a freshly signed set. Only GETs are retried after an HTTP error or timeout; writes (POST/DELETE) are retried only when the request never got through (name didn't resolve, connection refused), because a resent write can run twice on the site. A 2xx whose body still holds recoverable JSON is used as is; the `?rest_route=` fallback only runs when the site answered with an HTML page, and never for secret rotation.
- TLS certificates are verified by default; see [Security model](/docs/architecture/security-model).

### Dual-Variant Enrollment Handshake

When an operator enrolls a new site under **Sites → + Add Site** (`SitesController::store()`):
1. **Connection Key Decoding**: Decodes the base64 connection payload containing `url`, `secret`, and optional `variant: 'renegade'`.
2. **Variant Probing**:
   - If the connection key explicitly specifies `variant: 'renegade'`, Control probes `/wp-json/clockwork-renegade/v1/health` first.
   - If manual credentials or standard keys are provided, Control probes with automatic fallback across `['companion', 'renegade']`.
3. **Automatic Variant Assignment**:
   - If the Renegade endpoint returns 200 OK, the site is created with `companion_variant = 'renegade'`.
   - If Classic Companion returns 200 OK, `companion_variant = 'companion'`.
   - If neither endpoint responds, the operator receives an informative HTTP 404 message indicating neither variant was found.

Enrollment matches SpinupWP/Pressable imports for nightly plugin updates (`auto_updates_paused = false`) and kicks a one-shot Sucuri SiteCheck + Companion malware scan in the background so the Security tab is not empty until the next 02:00 UTC cron. It also starts one performance scan in the background (see [Performance scans](/docs/features/performance-scans)). WP core checksums stay SSH/Pressable-only; the nightly checksum run skips standalone sites rather than recording a failure for them. Enrolment sets `is_wordpress`, so the site joins the WordPress-only jobs (lockout and firewall pulls, plugin detection).

### Download Hub

Operators can download the latest release `.zip` packages for both editions directly from Clockwork Control at **[Plugin Downloads](/downloads)** (`route('downloads.index')`). Release zips (from `CLOCKWORK_RENEGADE_RELEASE_ZIP_URL` / the Companion equivalent) are verified before use: against `CLOCKWORK_RENEGADE_RELEASE_ZIP_SHA256` when pinned, otherwise against the release's published `<zip>.sha256`. With neither available the download is refused unless `CLOCKWORK_RELEASE_ZIP_REQUIRE_CHECKSUM=false`. The hub is directly linked from:
- **Sites List** (`/sites` header button)
- **Add Site** (`/sites/create` connection banner)
- **Global Settings Hub** (`/settings` Fleet Policies section)

