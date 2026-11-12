---
title: Settings & Operations Hub
section: Features
order: 90
updated: 2026-11-12
author: Aaron Reimann
tags: [settings, operations, fleet, hub, navigation]
tracks: [app/Http/Controllers/SettingsController.php, app/Http/Controllers/UsersSettingsController.php, app/Http/Middleware/EnsureUserIsAdmin.php, resources/views/settings/index.blade.php, resources/views/settings/_tabs.blade.php]
---

Lives at **`/settings`** (gear icon → "Settings Hub", or clicking any settings tab). Serves as the central command center for fleet configuration, API integrations, maintenance runbooks, and system administration.

Prior to the unified hub, settings consisted of more than 24 independent pages in a flat navigation dropdown. The Settings Hub organizes all configuration into five structured operational pillars, backed by real-time client-side search, a desktop mega-menu, and cohesive sub-navigation tabs.

## Admins vs operators

Most of the hub is readable by everyone, but changing anything is mostly an admin job. The rule (from `EnsureUserIsAdmin`): anything that changes fleet or server configuration or security posture, manages users, credentials, recipients or integrations, deletes records, or runs a root-level action on a server is admin-only. Operators keep viewing and routine site-level work.

What that looks like here:

* **Hidden from operators entirely:** API Credentials (`/settings/integrations`), Team & Users (`/settings/users`), AiRemedy settings, and the Setup Checklist (`/setup`). For operators the *Integrations & Alerts* tab lands on the Module Directory instead of API Credentials.
* **Read-only for operators:** the fleet settings pages (Gatekeeper, Exploit Shield, Scheduling & Ingest, Security Scans, Backup Relay, Care Plans, Agency Branding, module toggles, …). Operators can open them, but the save routes (`PATCH`) are behind the `admin` middleware and the forms don't render their controls.
* An operator on a brand-new, empty install sees the dashboard with a note rather than being bounced to the admin-only setup page.

See [Architecture → Security model](/docs/architecture/security-model) for the full boundary.

## The Five Operational Pillars

The hub categorizes settings and operational tools into five functional areas:

### 1. Overview
The launchpad and discovery index for the entire administration suite:
* **Settings Overview** (`/settings`) — Quick metrics, interactive search across all tools, and direct category jump cards.

### 2. Agency Branding
Unified agency white-label styling and client-facing branding:
* **Agency Branding & White Labeling** (`/settings/companion`) — Dedicated single-tool pillar housing the Master Agency Brand Palette (primary, accent, surface, text), Companion (wp-admin) header chrome & branding, Client Reports styling, and Plugin Notification Email templates. When viewing this pillar, single-tool secondary ribbon noise is automatically omitted. See [Companion & White Label](/docs/features/companion-branding).

### 3. Fleet Policies
Policies, fleet-wide plugins, and automated maintenance cadences:
* **Login Lockouts / Gatekeeper** (`/settings/gatekeeper`) — Configure native login lockout thresholds, progressive backoff durations, enterprise 429 page branding, and automated fleet sync.
* **WordPress Plugins** (`/settings/wordpress-plugins`) — Fleet-wide plugin version inventory, adoption metrics, and update tracking.
* **Scheduling & Ingest** (`/settings/ingest`) — Threat log ingestion frequency (Gatekeeper, Wordfence, nginx) and IP ban auto-approval policies.
* **Security Scans** (`/settings/security-scans`) — Daily vulnerability, checksum, and malware scan cadences.
* **Exploit Shield** (`/settings/exploit-shield`, shown when the module is enabled) — observe-only vs. ban mode, hit threshold, hourly ban cap and the signature whitelist. See [Exploit Shield](/docs/features/exploit-shield).
* **Care Plans Policy** (`/settings/care-plans`) — tiered care-plan enrollment vs. fleet-wide automated maintenance. See [Care plans & billing](/docs/features/care-plans-and-billing).
* **Backup Relay** (`/settings/backup-relay`) — Offsite S3/Glacier backup relay configuration and status monitoring.
*(Note: **Tag Management** (`/settings/tags`) is also accessible directly from the main Dashboard header and inline filter pills on `/` for rapid access).*


### 4. Integrations & Alerts
Outbound API credentials, ecosystem modules, and alerting channels:
* **API Credentials** (`/settings/integrations`, admin-only) — Store and validate cloud provider (DigitalOcean, Hetzner, Azure, Vultr, Linode) and hosting provider API tokens (encrypted at rest, never echoed back).
* **Module Directory** (`/settings/modules`) — Browse bundled and community extensions with trust tiers (`official`, `verified`, `community`).
* **Notifications & Alert Routing** (`/settings/notifications`) — Internal on-call emergency dispatch lists, off-hours quiet windows, phone verification, and client alert subscriber contacts with multi-channel routing (SMS & Email).
* **Slack Alerts** (`/settings/slack`) — Webhook integration and granular per-event notification toggles.
* **Mattermost Alerts** (`/settings/mattermost`) — Self-hosted chatops integration and webhook channels.
* **Bill.com Sync** (`/settings/bill-com`) — Automated recurring invoice synchronization and care plan reconciliation.
* **AiRemedy Autonomous Healing** (`/ai-remedy/settings`, admin-only; the triage console is `/ai-remedy`) — OpenRouter API keys, model selection (Claude Sonnet 4.5 default, Haiku 4.5, Sonnet 4, GPT-4o, GPT-4o Mini, DeepSeek-V3), execution safety threshold (Passive Observation vs Auto-Heal), cooldown window, and rate limiting. See [AiRemedy Autonomous Healing](/docs/features/ai-remedy).
* **Feedback Notes** (`/feedback`, shown when the module is enabled) — In-app point-and-click comment pins, threaded team discussions and AI prompt generation for Claude/Grok. The module itself is switched on/off in the Module Directory. See [Visual Feedback & Collaboration](/docs/features/feedback).

### 5. System & Workspace
Application governance, health diagnostics, and platform maintenance:
* **Team & Users** (`/settings/users`, admin-only) — Operator accounts, the sign-in allowlist, and roles (admin / operator). **Add User never changes an existing active account**: re-submitting it for an address that's already on the allowlist just says "already on the allowlist. Nothing was changed." (it used to overwrite the name, reset the password and silently demote an admin to operator). Role and password changes have their own audited actions. Add User only *restores* a revoked account, and that is logged. You can't revoke or remove the last administrator.
* **Core Updates** (`/settings/updates`) — Clockwork Control self-updater and Companion plugin fleet deployment breakdown.
* **Database Maintenance** (`/settings/maintenance`) — Database table statistics, cache clearing, and on-demand encrypted database exports.
* **Diagnostics & Health** (`/settings/diagnostics`) — Live health probes across redis, database, scheduler, queues, and outbound APIs.
* **Scheduled Jobs** (`/settings/scheduled-jobs`) — Every entry in the live cron schedule with its last outcome, duration, and a manual Run now trigger — see [Scheduled Jobs Dashboard](/docs/features/scheduled-jobs-dashboard).
* **Fleet Stats** (`/settings/weird-stats`) — Pre-warmed analytics on blocked attacks, top attacker ASNs, and botnets.
* **Setup Checklist** (`/setup`, admin-only) — First-run installation wizard and initial provider onboarding checklist.
* **Documentation** (`/docs`) — In-app team handbook, architecture docs, runbooks, and API catalogs.

## Live Search & Navigation

* **Instant Client-Side Filtering**: Powered by Alpine.js (`x-model="search"`). Filters all tool cards instantly by title, description, or keyword (e.g. typing `"slack"`, `"backup"`, `"palette"`, or `"token"` highlights matching cards in real time).
* **Settings Sub-Tabs (`settings._tabs.blade.php`)**: A persistent navigation block rendered above `<x-page-header>` on every settings view. Below the `lg` breakpoint, Tier 1 is a full-width picker that lists all five pillars (`Overview`, `Agency Branding`, `Fleet Policies`, `Integrations & Alerts`, `System & Workspace`) so long labels are never clipped. At `lg` and up it is the underline tab row. Tier 2 displays a wrapping tools ribbon when the active pillar contains multiple tools, omitting ribbon clutter for single-tool pillars like Agency Branding.
* **Mega-Menu Popover**: Desktop header gear icon opens a categorized popover menu matching the hub categories, providing single-click direct access to any destination.
* **Mobile Slide-Over Drawer**: Responsive navigation drawer containing quick access links to settings pillars, theme switching, and sign-out actions.
