<?php

namespace Modules\BillCom;

use App\Models\ActionLog;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Walks Bill.com Items + recent invoices to determine which sites are actively
 * on a care plan, then flips care_plan_enabled on those sites.
 *
 * RESPECTS the manual override: care_plan_override IS NOT NULL means the human
 * has set this explicitly and the sync must not touch care_plan_enabled.
 *
 * Algorithm (line-item-level, not customer-level):
 *   1. Pull Items, classify each via name regex (default /care plan/i).
 *      Cache the classification; respect existing manual overrides on items
 *      (regex_set=false means a human last classified, don't overwrite).
 *   2. Walk invoices in the care-plan window. For each LINE ITEM that
 *      references a care-plan-classified Item, extract every domain from
 *      THAT line item's description. Each extracted domain is a "site that's
 *      currently on a care plan."
 *   3. For every site WHERE care_plan_override IS NULL:
 *      - If the site's domain is in the active set → set care_plan_enabled = true.
 *      - Otherwise → set care_plan_enabled = false.
 *   4. Sites with care_plan_override IS NOT NULL are skipped.
 *
 * Domains are compared normalized (SiteDomainIndex / DomainNormalizer), so a
 * site stored as "www.example.com" is hit by a line naming "example.com",
 * and the extractor recognises every TLD a non-archived site uses.
 *
 * Why line-item-level not customer-level: a single customer can have multiple
 * sites, where some are care-plan'd and some aren't. One real customer, for
 * example, hosts client-l.example AND client-m.example — only the latter
 * is on a care plan. The customer-level algorithm flagged both incorrectly.
 *
 * Trade-off: care-plan line items whose description has NO domain (e.g. a
 * generic "Monthly maintenance" line) won't flag any site. That's a feature,
 * not a bug — silent flagging from generic line items would re-introduce the
 * ambiguous-line-item problem this rewrite fixed. If a real client lacks a
 * domain in their care-plan line item's description, the operator sets
 * care_plan_override on the site manually.
 */
class CarePlanSyncService
{
    public function __construct(
        protected BillComClient $client,
    ) {}

    /**
     * @return array{
     *     dry_run: bool,
     *     items_synced: int,
     *     care_plan_items_count: int,
     *     active_care_plan_domains: int,
     *     active_care_plan_customers: int,
     *     unmatched_care_plan_domains: array<string, int>,
     *     archived_care_plan_domains: array<string, int>,
     *     domain_collisions: array<string, int>,
     *     care_plan_lineitems_without_domain: int,
     *     sites_set_true: int,
     *     sites_set_false: int,
     *     sites_skipped_due_to_override: int,
     * }
     *
     * archived_care_plan_domains: active care-plan domains that only an
     *   archived Site has — kept out of unmatched_care_plan_domains so they
     *   don't read as "not in Clockwork yet".
     * domain_collisions: normalized domain => number of non-archived sites
     *   sharing it, where the sync had to pick one (exact match wins).
     *
     * Nothing is written when Bill.com's answer looks wrong rather than
     * real: no items, no invoices, no care-plan items, or more sites turning
     * off at once than care_plan_max_off_count / care_plan_max_off_share
     * allow (unless $allowMassOff). A successful but empty listing used to
     * switch every linked site off; the next day they all came back on, and
     * every report for that month was held for "your care plan began".
     *
     * @throws CarePlanSyncAborted
     */
    public function sync(int $windowDays, string $itemRegex, bool $dryRun = false, bool $allowMassOff = false): array
    {
        $stats = [
            'dry_run' => $dryRun,
            'items_synced' => 0,
            'care_plan_items_count' => 0,
            'active_care_plan_domains' => 0,
            'active_care_plan_customers' => 0,
            'unmatched_care_plan_domains' => [],
            'archived_care_plan_domains' => [],
            'domain_collisions' => [],
            'care_plan_lineitems_without_domain' => 0,
            'sites_set_true' => 0,
            'sites_set_false' => 0,
            'sites_skipped_due_to_override' => 0,
        ];

        $siteIndex = SiteDomainIndex::build();
        $extraTlds = $siteIndex->tlds();

        // 1. Sync + classify Items.
        $carePlanItemIds = [];
        $itemWrites = [];
        foreach ($this->client->items() as $row) {
            $id = (string) ($row['id'] ?? '');
            $name = (string) ($row['name'] ?? '');
            if ($id === '' || $name === '') {
                continue;
            }
            $stats['items_synced']++;

            $existing = BillComCarePlanItem::find($id);
            $regexMatches = preg_match($itemRegex, $name) === 1;

            // Don't clobber a human-set classification.
            if ($existing && ! $existing->regex_set) {
                $isCarePlan = $existing->is_care_plan;
            } else {
                $isCarePlan = $regexMatches;
            }

            if ($isCarePlan) {
                $carePlanItemIds[$id] = true;
                $stats['care_plan_items_count']++;
            }

            // Written once the checks below pass, with everything else.
            $itemWrites[$id] = [
                'name' => $name,
                'is_care_plan' => $isCarePlan,
                'regex_set' => $existing && ! $existing->regex_set ? false : true,
                'synced_at' => Carbon::now(),
            ];
        }

        if ($stats['items_synced'] === 0) {
            throw new CarePlanSyncAborted('Bill.com returned no items, so nothing was changed. Check the Bill.com connection and run the sync again.');
        }
        if ($carePlanItemIds === []) {
            throw new CarePlanSyncAborted("No Bill.com item matches the care-plan pattern {$itemRegex}, so nothing was changed: every site would have been switched off. Check the pattern or the item classifications.");
        }

        // 2. Walk invoices and build TWO active sets:
        //    a. Domain-level: extracted from line item descriptions when present
        //       (the precise case — used when a customer has multiple sites and
        //       only some are on care plans).
        //    b. Customer-level fallback: when a care-plan line item has NO
        //       extractable domain, mark the customer. Annual care-plan invoices
        //       often have generic descriptions like "WordPress Care Plan -
        //       12 months of backups, security scans..." with no per-site domain.
        //       For those, every site linked to the customer gets flagged.
        //
        // Trade-off: a customer with multiple sites all linked, only some
        // actually on a care plan, gets ALL their linked sites flagged when
        // there's an annual no-domain invoice. Mitigation: care_plan_override
        // lets the operator demote per-site manually.
        $since = Carbon::now()->subDays($windowDays);
        $activeDomains = []; // domain => true
        $activeCustomers = []; // customerId => true

        $invoiceCount = 0;
        foreach ($this->client->invoicesSince($since) as $invoice) {
            $invoiceCount++;
            $customerId = (string) ($invoice['customerId'] ?? '');
            $lineItems = is_array($invoice['invoiceLineItems'] ?? null) ? $invoice['invoiceLineItems'] : [];
            foreach ($lineItems as $li) {
                $itemId = (string) ($li['itemId'] ?? '');
                if ($itemId === '' || ! isset($carePlanItemIds[$itemId])) {
                    continue;
                }

                $desc = (string) ($li['description'] ?? '');
                $domains = InvoiceDomainExtractor::extractAll($desc, $extraTlds);
                if ($domains === []) {
                    $stats['care_plan_lineitems_without_domain']++;
                    if ($customerId !== '') {
                        $activeCustomers[$customerId] = true;
                    }

                    continue;
                }
                foreach ($domains as $domain) {
                    $activeDomains[$domain] = true;
                }
            }
        }
        $stats['active_care_plan_domains'] = count($activeDomains);
        $stats['active_care_plan_customers'] = count($activeCustomers);

        if ($invoiceCount === 0) {
            throw new CarePlanSyncAborted("Bill.com returned no invoices for the last {$windowDays} days, so nothing was changed. Check the Bill.com connection and run the sync again.");
        }

        // Resolve each active (normalized) domain to the one non-archived
        // site it names. When two sites normalize to the same domain, the
        // index picks the exact match and records the collision.
        $activeDomainBySiteId = []; // site id => active domain
        foreach ($activeDomains as $domain => $_) {
            $site = $siteIndex->find($domain);
            if ($site !== null) {
                $activeDomainBySiteId[$site->id] = $domain;
            }
        }

        // 3. Work out the change for every site without a manual override.
        $matchedDomains = [];
        $changes = []; // list of [Site, bool $shouldBeOnPlan, string $reason]
        $onBefore = 0;
        foreach (Site::query()->whereNotNull('bill_com_customer_id')->get() as $site) {
            if ($site->care_plan_override !== null) {
                $stats['sites_skipped_due_to_override']++;

                continue;
            }

            $onBefore += $site->care_plan_enabled ? 1 : 0;
            $domainHit = isset($activeDomainBySiteId[$site->id]);
            $customerHit = isset($activeCustomers[$site->bill_com_customer_id]);
            $shouldBeOnPlan = $domainHit || $customerHit;
            if ($domainHit) {
                $matchedDomains[$activeDomainBySiteId[$site->id]] = true;
            }

            if ($site->care_plan_enabled === $shouldBeOnPlan) {
                continue; // no change
            }

            $changes[] = [$site, $shouldBeOnPlan, $domainHit ? 'domain_match' : 'customer_match'];
            $shouldBeOnPlan ? $stats['sites_set_true']++ : $stats['sites_set_false']++;
        }

        // A sudden mass switch-off is far likelier to be a partial or odd
        // Bill.com answer than that many clients cancelling on one day.
        $maxCount = max(0, (int) config('clockwork.bill_com.care_plan_max_off_count', 3));
        $maxShare = (float) config('clockwork.bill_com.care_plan_max_off_share', 0.25);
        $allowedOff = max($maxCount, (int) floor($onBefore * $maxShare));
        if (! $allowMassOff && $stats['sites_set_false'] > $allowedOff) {
            throw new CarePlanSyncAborted(sprintf(
                'The sync would switch %d of %d care-plan sites off at once (more than the %d allowed), so nothing was changed. If that is right, run `php artisan clockwork:sync-bill-care-plans --allow-mass-off`.',
                $stats['sites_set_false'],
                $onBefore,
                $allowedOff,
            ));
        }

        if (! $dryRun) {
            foreach ($itemWrites as $id => $attributes) {
                BillComCarePlanItem::updateOrCreate(['id' => $id], $attributes);
            }
        }

        foreach ($changes as [$site, $shouldBeOnPlan, $reason]) {
            if ($dryRun) {
                Log::info('bill_com.care_plan_sync.would_change', [
                    'site' => $site->domain,
                    'from' => $site->care_plan_enabled,
                    'to' => $shouldBeOnPlan,
                    'reason' => $reason,
                ]);

                continue;
            }

            $previous = (bool) $site->care_plan_enabled;
            $site->forceFill(['care_plan_enabled' => $shouldBeOnPlan])->save();
            // Logged like the site page's toggle, so client reports can
            // tell when coverage began or ended. Written directly rather
            // than through ActionLogger, which would mirror a billing
            // change into the client's own wp-admin activity log.
            ActionLog::query()->create([
                'site_id' => $site->id,
                'action_type' => ActionLog::TYPE_CARE_PLAN_TOGGLED,
                'target' => $shouldBeOnPlan ? 'on' : 'off',
                'summary' => $shouldBeOnPlan
                    ? "Marked {$site->domain} as on a care plan (Bill.com sync)."
                    : "Marked {$site->domain} as NOT on a care plan (Bill.com sync).",
                'details' => ['previous' => $previous, 'now' => $shouldBeOnPlan, 'source' => 'bill_com', 'reason' => $reason],
                'ok' => true,
                'actor' => 'scheduled',
                'ran_at' => now(),
            ]);
        }

        // Active care-plan domains that didn't match any Site row — surface
        // these so the operator can see "Bill.com says X is on a care plan but X
        // isn't in Clockwork yet." A domain only an archived site has is listed
        // separately: it IS in Clockwork, just archived.
        foreach ($activeDomains as $domain => $_) {
            if (isset($matchedDomains[$domain])) {
                continue;
            }
            $bucket = $siteIndex->belongsToArchivedSite($domain) ? 'archived_care_plan_domains' : 'unmatched_care_plan_domains';
            $stats[$bucket][$domain] = 1;
        }

        $stats['domain_collisions'] = $siteIndex->collisions();

        return $stats;
    }
}
