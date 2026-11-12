---
title: Care plans + billing
section: Features
order: 100
updated: 2026-11-12
author: Aaron Reimann
tags: [care-plan, billing, bill-com, pressable, work-logs, reports]
tracks: [modules/BillCom/**, app/Http/Controllers/SiteWorkLogsController.php, resources/views/dashboard/site/widgets/_widget-work_logs.blade.php, app/Models/SiteWorkLog.php, app/Http/Controllers/CarePlanSettingsController.php]
---

Care-plan sites get the premium tier of monitoring. The flag (`sites.care_plan_enabled`) drives which scans run, which Companion admin pages show real data, and how the Updates tab is labelled. Bill.com sync flips the flag automatically based on actual invoicing — with a manual override per site for edge cases. Operators can also log manual effort hours via per-site Work Logs for client reports.

## What care plan unlocks

| Feature | Hosting (default) | Care plan |
|---|---|---|
| Backups | 30-day retention (DO Spaces or S3 Glacier) — SpinupWP/standalone sites; Pressable sites get provider API window | 90-day retention |
| Uptime monitoring | ✅ | ✅ |
| Domain blacklist scan | ✅ daily | ✅ daily |
| Sucuri SiteCheck malware scan | — | ✅ daily |
| WordPress core checksums | — | ✅ daily |
| Lighthouse performance scan (GTmetrix, or Pressable's own report for Pressable sites) | — | ✅ nightly |
| Managed plugin / theme / core updates | — | ✅ |
| Companion Performance + Security pages | shows what care plan would add | full data |
| Client Report Work Logs | — | ✅ manual hours & task tracking |

The hosting tier is the default for every site this operator hosts. Care plan is a per-site boolean on top, and applies the same way regardless of hosting provider — the retention-window caveat above is the one place a Pressable site's care-plan benefit genuinely looks different from a SpinupWP site's.

## How the flag flips

Two paths can change `care_plan_enabled`:

1. **Bill.com sync** (`clockwork:sync-bill-care-plans`, daily 01:30, after the 01:00 customer sync) — flips the flag based on whether the Bill.com customer linked to the site has a recent invoice with a care-plan-classified line item. Default care-plan-Item regex is `/care plan/i`; tunable via `CLOCKWORK_BILL_COM_CARE_PLAN_ITEM_REGEX`. Each flip is logged as a local-only `care_plan_toggled` action-log entry (`details.source = bill_com`).
2. **Manual override** — the per-site Settings → Billing block (admin-only). "Mark on care plan" / "Mark off care plan" sets `care_plan_override` (bool); "Let Bill.com decide" clears it back to NULL.

**Mass switch-off guard.** A successful-but-empty answer from Bill.com used to switch every linked site off for a day (and then back on, which held that month's client reports as "care plan began …"). The sync now writes **nothing** (items or sites) and fails, logged as a failed Bill.com sync, when Bill.com returns no items, no invoices in the window, or no item matching the care-plan pattern, or when more sites would switch off in one run than the larger of `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_COUNT` (default 3) and `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_SHARE` (default `0.25`, i.e. 25%) of the sites currently on a plan. If you've checked that the switch-off is real, run it once with `php artisan clockwork:sync-bill-care-plans --allow-mass-off` (try `--dry-run` first).

**`care_plan_override` is the gate:**

- `NULL` → Bill.com sync may write `care_plan_enabled` freely.
- `true` / `false` → manual override, sync MUST NOT touch the column.

## Per-site Settings → Billing

Three controls:

- **Linked customer** — read-only display of `bill_com_customer_name` + `bill_com_linked_via_invoice` (which invoice proved the link). Renders "Not linked" when no Bill.com row matches.
- **Care plan toggle** — Mark on / off care plan (sets the override) or Let Bill.com decide (clears it).
- **Linked-by-invoice audit** — shows the last sync timestamp.

## /settings/bill-com

The fleet-wide Bill.com control panel:

- Credentials configured / not.
- Last customer-sync run + summary.
- Last care-plan sync run + summary.
- Manual "Run sync now" buttons for both syncs (admin-only).

Credentials and the enabled switch are read database-first (saved on this page), with `.env` as the fallback, by the page, the nav and the scheduler alike. (Before, credentials saved in the UI made "Run sync now" say "not configured" and the nightly syncs never ran.) If credentials aren't configured, the syncs no-op silently — the page shows "Bill.com integration disabled."

## /settings/care-plans (Global Care Plan Policy)

Managed by `CarePlanSettingsController`, this control panel provides fleet-wide governance over the care plan engine:

- **Master Policy Switch (`care_plans.enabled`, admin-only to change)**: Persisted in `app_settings` (defaults to `config('clockwork.care_plans.enabled', true)`). When toggled off, automated care-plan tasks and checks across the entire system are globally suspended.
- **Fleet Metrics Overview**: Displays total sites in the fleet, sites actively enrolled on a care plan (`sites.care_plan_enabled = true`), and enrolled care plan sites with automated nightly updates active (`auto_updates_paused = false`).

## How linking works

Bill.com's API has very thin metadata — no custom fields, no notes. We can't directly match a customer to a site. What works for our dataset is two operator-side conventions:

1. **Every line item description contains the site domain.** `"Website hosting for example-client.com"`, `"http://www.example-client.com — Plugin updates, backups..."`. We extract the first plausible domain per line item.
2. **The care-plan offering uses a consistent Item name.** Default regex `/care plan/i`; override via env if you rename.

Both syncs walk recent invoices (1095 days for customer linking, 400 days for care-plan detection — catches both monthly and annual invoicing cadences). Pick the most-recent-invoice when a site appears in multiple, so the audit trail reflects the freshest evidence.

See [Integrations → Bill.com](/docs/integrations/bill-com) for the full mechanics.

## Override use cases

- **Customer pays out-of-band.** Cash, Stripe, whatever — they're not in Bill.com but they're on care plan. Mark on care plan.
- **Customer is in Bill.com but not yet billed.** Onboarded today, first invoice next month. Mark on care plan until the first invoice clears.
- **Customer cancelled, but you want to keep care-plan features active for a few days.** Mark on care plan. Remember to clear the override when you're ready.
- **Bill.com has the wrong domain in the invoice description.** Wrong site got linked. Mark off care plan on the wrong one and on for the right one until the next invoice fixes the audit trail.

## Disabling Bill.com sync entirely

Set `CLOCKWORK_BILL_COM_ENABLED=false`. The daily syncs become no-ops. All `care_plan_enabled` values stay where they are. Manual toggles still work. Useful when migrating accounting systems.

## Client Report Work Logs (`SiteWorkLogsController`)

Care plans frequently include manual retainer hours, bespoke troubleshooting, or maintenance tasks outside of automated scans. The **Work log** widget on each site's dashboard (`_widget-work_logs`, posting to `/sites/{id}/work-logs`) enables operators to log manual effort:
- **Attributes**: Date worked (`worked_on`), duration in decimal hours (`hours`), and a markdown description of the work performed (`description`).
- **Client Report Inclusion**: Stored in `site_work_logs` and automatically aggregated into monthly client reports generated by `clockwork:send-client-reports` (see [Client reports](/docs/features/client-reports)).

## Gotchas

- **Sync respects override per-site.** You can override one site without disabling sync globally.
- **`care_plan_override` is `nullable boolean`.** Three values matter — NULL, true, false. Don't write `0` or `''`.
- **Read-only.** We never push to Bill.com. If we ever need to (auto-create an invoice from work performed), that's a separate plan.
