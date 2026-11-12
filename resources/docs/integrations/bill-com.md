---
title: Bill.com
section: Integrations
order: 40
updated: 2026-11-12
author: Aaron Reimann
tags: [integrations, billing, bill-com, care-plan]
tracks: [modules/BillCom/**, app/Support/DomainNormalizer.php]
---

Read-only sync against Bill.com. Two daily commands link sites to customers (via domain extraction from invoice line items) and flip `care_plan_enabled` based on whether the customer has a recent invoice with a care-plan line item.

## Why we use it

Before this, `care_plan_enabled` was a manual toggle. the operator had to remember to flip it for new clients and demote when a client cancelled. The flag drives the Updates tab banner ("included" vs "billable"), the `/maintenance-history` rollup, and which sites get the daily Lighthouse + weekly Sucuri + daily core-checksums scans. A wrong flag is silent revenue leakage on one side and the wrong client experience on the other.

Bill.com is the source of truth for who's actually paying for what. The sync makes the flag follow the invoicing.

## Setup

1. Generate a developer key at `developer.bill.com`.
2. Either save the credentials under **Settings → Integrations** (admin-only; stored encrypted in the database), or set them in `.env`. The database wins when both are set — the client, the nav, the `/settings/bill-com` page and the nightly scheduler gate all read through the same `CredentialResolver` (database first, `.env` fallback). Older builds had the settings page and scheduler reading `.env` only, so UI-saved credentials made "Run sync now" claim "not configured" and the nightly syncs never ran.

   ```
   CLOCKWORK_BILL_COM_ENABLED=true
   CLOCKWORK_BILL_COM_USERNAME=...
   CLOCKWORK_BILL_COM_PASSWORD=...
   CLOCKWORK_BILL_COM_ORG_ID=...
   CLOCKWORK_BILL_COM_DEV_KEY=...
   ```

3. Test (always works regardless of the `ENABLED` toggle):

```bash
php artisan clockwork:bill-com-test
```

Verifies credentials, lists first 5 customers + items. (`clockwork:sync-bill-customers` and `clockwork:sync-bill-care-plans` can also be run by hand regardless of the toggle; both take `--dry-run`.)

## Auth

Session-based. `POST /Login.json` with username/password/orgId/devKey returns a `sessionId`; we cache it in Laravel's cache for 25 min. On 401 we re-login automatically (sessions expire after ~35 min of inactivity).

**API base is v2, not v3.** Bill.com's docs claim v3 lives at `gateway.bill.com` — that hostname has no DNS records. v2 at `api.bill.com/api/v2` is what actually works for standard accounts.

## Endpoints we call

Base URL `https://api.bill.com/api/v2`.

| Method | Path | Purpose |
|---|---|---|
| POST | `/Login.json` | Authenticate, get sessionId. |
| POST | `/List/Customer.json` | Customer list, paginated 100/page. |
| POST | `/List/Item.json` | Product / service catalog. |
| POST | `/List/Invoice.json` | Invoice list with `invoiceDate:gte:YYYY-MM-DD` filter. |

We never write to Bill.com.

## Files

Everything lives in the `modules/BillCom/` module (package `clockwork/bill-com`):

- `modules/BillCom/src/BillComClient.php` — session client; generators for `customers()`, `items()`, `invoicesSince()` so callers don't materialise the full result set.
- `modules/BillCom/src/InvoiceDomainExtractor.php` — pure-function regex extractor. Recognises a fixed TLD list (com / org / net / io / co / us / gov / edu) plus every TLD a non-archived site uses (passed in per sync).
- `modules/BillCom/src/SiteDomainIndex.php` — normalized lookup of sites by domain, built once per sync (see "Domain matching" below).
- `app/Support/DomainNormalizer.php` — shared domain normalizer (lowercase; strips scheme, path, query, port, trailing dot and a leading `www.`).
- `modules/BillCom/src/CustomerSyncService.php` — pulls customers + invoices, links sites by domain.
- `modules/BillCom/src/CarePlanSyncService.php` — classifies items via regex, walks invoices, sets `care_plan_enabled`. Throws `CarePlanSyncAborted` when the answer looks incomplete (see below).
- `modules/BillCom/src/Console/{BillComTest,SyncBillCustomers,SyncBillCarePlans}.php`
- `modules/BillCom/src/BillComSettingsController.php` + `modules/BillCom/routes/web.php` (the `/settings/bill-com` page)
- `modules/BillCom/src/BillComCheck.php` — the `/settings/diagnostics` probe.
- Config: `config/clockwork.php` → `bill_com` key.

## Scheduled jobs that depend on it

| Cadence | Command |
|---|---|
| daily 01:00 UTC | `clockwork:sync-bill-customers` — pull customers + invoices in window, extract domains, link sites. Picks the most-recent invoice when a site appears in multiple. |
| daily 01:30 UTC | `clockwork:sync-bill-care-plans` — classify items, walk invoices, set `care_plan_enabled` on linked sites whose `care_plan_override IS NULL`. |

Both gated on the Bill.com **enabled** switch (database first, `CLOCKWORK_BILL_COM_ENABLED` fallback). Both write `bill_com_sync` rows to `action_logs` so runs surface on `/maintenance-history`.

## Safety rails on the care-plan sync

A successful-but-empty answer from Bill.com once switched `care_plan_enabled` off on every linked site; the next day they all flipped back on, and those toggles landed inside the new reporting period, so every client report that month got held. The care-plan sync now **writes nothing** (neither items nor sites) and fails — logged as a failed `bill_com_sync` run — when:

- Bill.com returns **no items**,
- no item matches the care-plan pattern (`CLOCKWORK_BILL_COM_CARE_PLAN_ITEM_REGEX`) — every site would otherwise be switched off,
- Bill.com returns **no invoices** in the window, or
- more sites would switch **off** in one run than the larger of `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_COUNT` (default **3**) and `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_SHARE` (default **0.25**, i.e. 25%) of the sites currently on a plan.

If a big drop really is right (a client with many sites cancelled), check it with `--dry-run`, then apply it once from the CLI:

```bash
php artisan clockwork:sync-bill-care-plans --dry-run
php artisan clockwork:sync-bill-care-plans --allow-mass-off
```

The **Run care-plan sync now** button on `/settings/bill-com` never passes `--allow-mass-off`; it shows the abort message instead.

## How linking actually works

Bill.com's API has very thin metadata: customers have no custom fields and no notes; invoice line items have no product code, only a free-text `description`. Direct customer-to-site matching is impossible because the billing email rarely matches the site domain.

What works is two specific operator-side conventions:

1. **Every line item description contains the site domain.** Examples observed: `"Website hosting for example-client.com"`, `"http://www.example-client.com - - Plugin updates, backups, security scans, etc."`. The extractor pulls the first plausible domain and we match against `Site::domain`.
2. **The care-plan offering uses a consistent Item name** — default regex `/care plan/i`. Override via `CLOCKWORK_BILL_COM_CARE_PLAN_ITEM_REGEX`.

If either convention breaks (the operator stops including domains, or starts using inconsistent Item names), the relevant half silently degrades. The `bill_com_linked_via_invoice` audit column shows which invoice proved each link.

### Domain matching

Both syncs build a `SiteDomainIndex` once per run and compare domains normalized on both sides, so a site stored as `www.example.com` matches a line that says `example.com` or `http://www.example.com/`, and the other way round. The extractor also accepts every TLD a non-archived site uses, so a fleet domain on `.tv`, `.law` or similar is recognised without opening the pattern to every dotted word.

What the run report (console output and the `bill_com_sync` action-log details) separates out:

- `unmatched_domains` / `unmatched_care_plan_domains` — named in invoices, no matching site (care-plan sync: no linked, non-overridden site hit).
- `archived_site_domains` / `archived_care_plan_domains` — named in invoices, but only an archived site has that domain. Never linked or flagged; listed apart so they don't read as missing from Clockwork.
- `domain_collisions` — normalized domain → number of non-archived sites sharing it (e.g. an apex site and its `www.` twin both live). The sync uses the site whose stored domain matches exactly (falling back to the lowest id) and reports the key so the duplicate can be archived or consolidated.

## `/settings/bill-com` — control panel (`BillComSettingsController`)

The fleet-wide status page for this integration. Everything on it is read from the resolved credentials or already-synced local tables — the page never calls the Bill.com API itself except when you click a run button.

What it shows:

- **Configured?** — `credentialsConfigured()` checks all four values (username, password, org ID, dev key) are non-empty, reading the database first and `.env` second. Credentials themselves are never displayed, only the boolean.
- **Enabled?** — the separate enabled switch (database or `CLOCKWORK_BILL_COM_ENABLED`). You can have valid credentials configured but sync disabled (e.g. mid-migration to another accounting system).
- **Last 10 sync runs** — `ActionLog` rows where `action_type = 'bill_com_sync'`, newest first. Same table `/maintenance-history` reads, so this page and that page never disagree about run history.
- **Linked-site count** — `Site::whereNotNull('bill_com_customer_id')->count()` against the total site count, so you can eyeball how much of the fleet has a Bill.com match.
- **Cached customer count** — size of the local `bill_com_customers` mirror table.
- **Care-plan items** — every row from `bill_com_care_plan_items` where `is_care_plan = true`: the cached, classified Bill.com product/service catalog. Each Item is classified by the `CLOCKWORK_BILL_COM_CARE_PLAN_ITEM_REGEX` regex at sync time (`regex_set = true`), but a human can flip `is_care_plan` by hand for one Item without touching the regex — when `regex_set` is false, the sync won't re-classify that Item on the next run. The page shows the regex string alongside the list so you can see why each Item did or didn't match.

Two buttons, both **admin-only**, each gated on `credentialsConfigured()` returning true (otherwise a flash error tells you to save credentials first):

- **Run customer sync now** (`POST /settings/bill-com/run-customer-sync`) — runs `CustomerSyncService::sync()` synchronously, in-request, using the configured `customer_link_window_days`. Flashes a summary: customers cached, sites linked, unmatched-domain count.
- **Run care-plan sync now** (`POST /settings/bill-com/run-care-plan-sync`) — runs `CarePlanSyncService::sync()` synchronously using `care_plan_window_days` + the classification regex. Flashes: sites flipped on, sites flipped off, sites skipped due to a manual `care_plan_override` — or the abort reason when a safety rail tripped.

Both run inline rather than queued — at fleet scale (~150 sites, ~50 customers, low hundreds of invoices/year) a full sync finishes in well under a minute, so there's no need for a job + polling UI.

See [Features → Care plans + billing](/docs/features/care-plans-and-billing) for the per-site override UI and the day-to-day operator workflow this page supports.

## Manual override

`sites.care_plan_override`:

- `NULL` → sync may write `care_plan_enabled` freely.
- `true` / `false` → manual override, sync **must not** touch the column.

UI: Settings → Billing on the per-site page. "Mark on/off care plan" sets the override; "Let Bill.com decide" clears it back to NULL.

## Window tuning

| Variable | Default | What it does |
|---|---|---|
| `CLOCKWORK_BILL_COM_CUSTOMER_LINK_WINDOW_DAYS` | `1095` | 3 years of invoice history walked for site↔customer linking. |
| `CLOCKWORK_BILL_COM_CARE_PLAN_WINDOW_DAYS` | `400` | Catches both monthly and annual invoicing. A yearly invoice from 13 months ago still flags the customer. |
| `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_COUNT` | `3` | Mass switch-off guard: the sync aborts if more sites would go off than the larger of this… |
| `CLOCKWORK_BILL_COM_CARE_PLAN_MAX_OFF_SHARE` | `0.25` | …and this share of the sites currently on a plan. Override once with `--allow-mass-off`. |
| `CLOCKWORK_BILL_COM_TIMEOUT` | `30` | HTTP timeout (seconds) for Bill.com API calls. |

## Gotchas

- **Filter syntax is `field:op:value`.** We use `invoiceDate:gte:YYYY-MM-DD`.
- **Pagination cursor is `nextPage`** in the response, passed back as the `nextPage` query parameter.
- **No sandbox in use.** the operator's account doesn't have one; read-only is fine against production.
- **Pagination cap is 200 pages (20k rows)** per endpoint to prevent runaway loops. Adjust if the agency grows past that.
