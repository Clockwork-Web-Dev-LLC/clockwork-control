# Clockwork Control

[![Tests](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/actions/workflows/tests.yml/badge.svg)](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/actions/workflows/tests.yml)
[![Coverage](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FClockwork-Web-Dev-LLC%2Fclockwork-control%2Fmain%2F.github%2Fbadges%2Fcoverage.json)](https://github.com/Clockwork-Web-Dev-LLC/clockwork-control/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Clockwork Control** is a self-hosted control panel and fleet monitor for agencies and freelancers managing a portfolio of WordPress sites. It watches server health, site uptime, SSL, traffic, security, and performance — and surfaces what needs human attention before a client notices.

It's meant to run on your own infrastructure, not as a hosted SaaS: the database holds real fleet credentials (SSH keys, DB passwords, API tokens), so it belongs on a machine you control, with the app server on loopback and — if your team needs it from elsewhere — published through something like a Cloudflare Tunnel rather than an open port. It doesn't provision or run servers itself — point it at servers/sites you already host (SpinupWP, Cloudways, GridPane, TurnkeyWP, Pressable, WP Engine, Kinsta, or your own DigitalOcean/Hetzner/Vultr/Linode/Azure machines) and it watches them.

> **Before you rely on this in production**, read [DISCLAIMER.md](DISCLAIMER.md) — this software holds real credentials and can take real automated actions on your fleet. It's provided under the MIT license with no warranty, and you use it at your own risk.

## What it does

- **Server health** — cloud-provider metrics every 5 minutes; hot servers turn yellow/red on the dashboard. DigitalOcean, Hetzner, Vultr, Linode, Azure and Cloudways-provisioned servers supported out of the box, with an alert when the provider reports an instance off, suspended or locked.
- **Uptime + SSL** — HTTP probes with chat alerts on transitions; per-site cert tracking.
- **Attack detection + bans** — nginx log tailing, Gatekeeper native login attack protection (replacing third-party plugins with zero client-facing ads or scare tactics), Wordfence ingest and Exploit Shield probe signatures feed a review queue. A human approves every ban (or auto-ban triggers on configured servers); approved blocks go out via fail2ban over SSH. Control's own egress IPs and fleet servers are never banned.
- **AiRemedy (optional)** — LLM-assisted diagnosis of server spikes and site outages via OpenRouter, with tiered approval before anything runs.
- **Security scans** — Sucuri SiteCheck, domain blacklists, WP core checksum verification, and an in-WP malware probe, consolidated on the `/issues` page.
- **Performance scans** — Lighthouse scores via GTmetrix (PSI fallback), or a hosting provider's own native scan engine where one exists.
- **Updates** — apt-update visibility per server with bulk patch queueing, plus nightly WordPress plugin auto-updates.
- **Companion plugin** — a regular WordPress plugin with signed REST endpoints on each site and a top-level **Clockwork** menu in wp-admin so clients see what's being monitored for them. (Clockwork Renegade is the public, GPL variant for sites you don't manage at the server level.)
- **Client reports, backups relay, contact-form testing, email-auth checks, traffic/capacity rollups** — and more; see the docs.
- **SEO suite (`modules/Seo`, optional)** — Google Search Console and GA4 sync, DataForSEO keyword metrics, rank tracking, keyword maps, competitor/keyword-gap research, full-site technical audits, backlinks, and AI visibility tracking (ChatGPT, Gemini, Google AI Mode), all protected by per-feature spending caps.
- **Claude access (`modules/Mcp`, optional)** — an OAuth-authenticated MCP server (`/mcp` for claude.ai/Cowork and local stdio for Claude Code) exposing read-only and audited SEO tools to Claude with before/after action logging.
- **Seven hosting providers out of the box** — SpinupWP, Cloudways, GridPane and TurnkeyWP (real servers, SSH) and Pressable, WP Engine and Kinsta (API / per-site SSH, no server row) — behind a `HostingProvider` contract, so the next one is a module away, not a rewrite.

## Module system

`modules/` holds 38 self-contained packages: `Core` plus

| Kind | Modules |
|---|---|
| Cloud providers (5) | DigitalOcean, Hetzner, Vultr, Linode, Azure |
| Hosting providers (7) | SpinupWp, Cloudways (also a cloud provider), GridPane, TurnkeyWp, Pressable, WPEngine, Kinsta |
| Sign-in (3) | AuthGoogle, AuthGitHub, AuthMicrosoft |
| Notifications (4) | Mattermost, Slack, ClientSlack, Twilio (SMS) |
| Scanners (3) | GTmetrix, PageSpeedInsights, Sucuri |
| Features (15) | AiRemedy, BackupRelay, BillCom, ClientManagement, ClientReports, CodeSnippets, CommentModeration, ContactForms, EmailAuth, ExploitShield, Feedback, Gatekeeper, Mcp, Seo, SiteMaintenance |

Providers are self-contained modules, each implementing a small contract (`Modules\Core\Contracts\CloudProvider` or `HostingProvider` — Cloudways implements both) and registering itself — its credential fields, its diagnostics check, its scheduled jobs — with `Modules\Core\ModuleRegistry`. Nothing in core app code hardcodes a provider list. Adding a new cloud or hosting provider means writing a new module, not touching a dozen files across the app. See [Reference → Artisan commands](resources/docs/reference/artisan-commands.md) and the existing `modules/Azure`/`modules/Pressable` directories for the pattern to follow.

## Docs

The real documentation is the in-app docs site: markdown files in [`resources/docs/`](resources/docs/), rendered at `/docs` when the app is running. Start with **Getting Started → Welcome** and **Architecture → System overview**. Conventions for editing pages are in [`resources/docs/_conventions.md`](resources/docs/_conventions.md).

## Stack

Laravel 13 on PHP 8.4, MySQL, server-rendered Blade with Tailwind 4 + Alpine.js + ECharts, built by Vite. SSH via phpseclib. Deliberately traditional MVC — no SPA, no Redis required.

**Sign-in**: local email/password is always available; Google, GitHub and Microsoft (Entra ID) sign-in come from the `AuthGoogle`/`AuthGitHub`/`AuthMicrosoft` modules and appear once configured. Every method checks the same database allowlist — self-provisioning is intentionally not supported, a `users` row *is* the allowlist. The web installer creates the first admin; `php artisan clockwork:add-user` and `clockwork:set-password` work from the CLI. Users are **admins** (configuration, credentials, security posture) or **operators** (routine site work). See [Architecture → Security model](resources/docs/architecture/security-model.md).

## Quickstart

Full walkthrough: [Getting Started → Local dev setup](resources/docs/getting-started/local-dev.md). The short version:

For a real install, use the web installer — see [Getting Started → Installation](resources/docs/getting-started/installation.md). For development:

```bash
mysql -uroot -e "CREATE DATABASE clockwork CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
composer setup                      # install + .env + key + migrate + npm install
php artisan clockwork:add-user you@example.com --name="Your Name"   # allowlist (admin)
php artisan clockwork:set-password you@example.com                  # prompts for a local password

# Two terminals — the scheduler is load-bearing, not optional:
php artisan serve                   # http://127.0.0.1:8000
php artisan schedule:work           # without this, nothing polls, drains, or scans

npm run dev                         # third terminal, only for frontend work
```

Sign in with that email and password. OAuth (`GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`, and the GitHub/Microsoft equivalents) is optional. Everything else — cloud/hosting provider tokens, chat webhooks, security-feed keys — is optional; a feature no-ops when its credential is blank, and every credential can also be entered later through **Settings → API credentials** in the app itself instead of `.env`. On a genuinely empty install (no servers, no sites) the dashboard redirects to a **Setup** checklist showing exactly what's configured and what isn't.

To populate inventory from a real fleet, set your hosting provider's token and run `php artisan clockwork:import-spinupwp` (or `clockwork:import-pressable`).

## Tests + quality

```bash
composer format         # Pint (PHP) + Biome (JS/TS) code formatting
composer check          # Full static gate: Pint + PHPStan + Biome + tsc
composer gate           # Pre-merge gate: composer check + full Pest test suite
./vendor/bin/pest       # Run test suite directly (Pest, in-memory SQLite, no setup)
```

Pre-commit git hooks (`.githooks/pre-commit`) run automatically (configured via `composer setup`) to enforce secret scanning via `gitleaks`, filename pattern guards, Pint, Biome, and TypeScript compilation checks.

See [tests/README.md](tests/README.md) for the conventions the suite follows — factories, HTTP-fake fixtures, the authenticated-page trait, and how to mock the classes tests must never let touch real infrastructure.

## Repo layout

| Path | What |
|---|---|
| `app/Console/Commands/` | Every `clockwork:*` command — most of the system's verbs live here. |
| `app/Services/` | One directory per core integration/domain (Companion, Cloudflare, Security, Performance, …). |
| `modules/` | Self-contained provider, sign-in, notification and feature modules — see "Module system" above. |
| `routes/console.php` | The full schedule, heavily commented. |
| `resources/docs/` | The docs site (rendered at `/docs`). |

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Author

Clockwork Control was built by [Aaron Reimann](https://github.com/aaronreimann) / [Clockwork Web Dev](https://clockworkwd.com).

## License

MIT — see [LICENSE](LICENSE).
