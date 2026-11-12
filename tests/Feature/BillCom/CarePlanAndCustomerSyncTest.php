<?php

namespace Tests\Feature\BillCom;

use App\Models\ActionLog;
use App\Models\Site;
use Mockery;
use Modules\BillCom\BillComCarePlanItem;
use Modules\BillCom\BillComClient;
use Modules\BillCom\BillComCustomer;
use Modules\BillCom\CarePlanSyncAborted;
use Modules\BillCom\CarePlanSyncService;
use Modules\BillCom\CustomerSyncService;

/**
 * Billing-correctness coverage for CustomerSyncService + CarePlanSyncService.
 *
 * BillComClient is a concrete, constructor-heavy class (real HTTP calls via
 * Http:: inside private methods) with no interface, so rather than fake HTTP
 * responses we Mockery::mock(BillComClient::class) directly and hand the mock
 * to the service constructor — the same "no factory needed, just build the
 * real row" spirit as tests/Feature/Models/SiteRelationshipsAndCastsTest.php
 * uses for BillComCustomer (no Database\Factories\Modules\* autoload path
 * exists, so BillComCustomer::create() is used directly here too).
 *
 * Generators: BillComClient::customers()/items()/invoicesSince() are typed
 * \Generator returns, so mocked responses are supplied via andReturnUsing()
 * closures containing yield — calling such a closure produces a Generator,
 * matching the real return type.
 */
function billComClientMock(array $customers = [], array $items = [], array $invoices = []): BillComClient
{
    $mock = Mockery::mock(BillComClient::class);
    $mock->shouldReceive('customers')->andReturnUsing(function () use ($customers) {
        yield from $customers;
    })->byDefault();
    $mock->shouldReceive('items')->andReturnUsing(function () use ($items) {
        yield from $items;
    })->byDefault();
    $mock->shouldReceive('invoicesSince')->andReturnUsing(function () use ($invoices) {
        yield from $invoices;
    })->byDefault();

    return $mock;
}

describe('CustomerSyncService::sync()', function () {
    it('links a site to the right BillComCustomer when its domain matches an invoice line item description', function () {
        $site = Site::factory()->create([
            'domain' => 'clientsite.com',
            'bill_com_customer_id' => null,
            'bill_com_customer_name' => null,
            'bill_com_linked_via_invoice' => null,
            'bill_com_linked_at' => null,
        ]);

        $client = billComClientMock(
            customers: [
                ['id' => '0cuABC123', 'name' => 'Acme Corp', 'companyName' => 'Acme Corporation', 'email' => 'billing@acme.example', 'archived' => false],
            ],
            invoices: [
                [
                    'customerId' => '0cuABC123',
                    'invoiceNumber' => 'INV-1001',
                    'invoiceDate' => '2026-08-01',
                    'invoiceLineItems' => [
                        ['itemId' => 'item-1', 'description' => 'Website hosting for clientsite.com'],
                    ],
                ],
            ],
        );

        $stats = (new CustomerSyncService($client))->sync(windowDays: 365);

        $site->refresh();
        expect($site->bill_com_customer_id)->toBe('0cuABC123')
            ->and($site->bill_com_customer_name)->toBe('Acme Corp')
            ->and($site->bill_com_linked_via_invoice)->toBe('INV-1001')
            ->and($site->bill_com_linked_at)->not->toBeNull()
            ->and($stats['sites_linked'])->toBe(1)
            ->and($stats['sites_relinked'])->toBe(0);

        expect(BillComCustomer::find('0cuABC123'))
            ->not->toBeNull()
            ->name->toBe('Acme Corp');
    });

    it('leaves a site with no matching invoice line item untouched (no false-positive linking)', function () {
        $site = Site::factory()->create([
            'domain' => 'unrelated-site.com',
            'bill_com_customer_id' => null,
            'bill_com_customer_name' => null,
            'bill_com_linked_via_invoice' => null,
            'bill_com_linked_at' => null,
        ]);

        $client = billComClientMock(
            customers: [
                ['id' => '0cuXYZ999', 'name' => 'Other Client', 'archived' => false],
            ],
            invoices: [
                [
                    'customerId' => '0cuXYZ999',
                    'invoiceNumber' => 'INV-2002',
                    'invoiceDate' => '2026-08-01',
                    'invoiceLineItems' => [
                        ['itemId' => 'item-1', 'description' => 'Website hosting for somewhere-else.com'],
                    ],
                ],
            ],
        );

        $stats = (new CustomerSyncService($client))->sync(windowDays: 365);

        $site->refresh();
        expect($site->bill_com_customer_id)->toBeNull()
            ->and($site->bill_com_customer_name)->toBeNull()
            ->and($site->bill_com_linked_via_invoice)->toBeNull()
            ->and($site->bill_com_linked_at)->toBeNull()
            ->and($stats['sites_linked'])->toBe(0)
            ->and($stats['unmatched_domains'])->toHaveKey('somewhere-else.com');
    });
});

describe('CarePlanSyncService::sync()', function () {
    it('flips care_plan_enabled to true for a site whose invoice line item names a care-plan item and its domain', function () {
        $customer = BillComCustomer::create([
            'id' => '0cuCAREPLAN1',
            'name' => 'Care Plan Client',
            'archived' => false,
        ]);

        $site = Site::factory()->create([
            'domain' => 'careplansite.com',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => false,
            'care_plan_override' => null,
        ]);

        $client = billComClientMock(
            items: [
                ['id' => 'item-care-1', 'name' => 'Care Plan - Monthly'],
            ],
            invoices: [
                [
                    'customerId' => $customer->id,
                    'invoiceNumber' => 'INV-3003',
                    'invoiceDate' => '2026-08-15',
                    'invoiceLineItems' => [
                        ['itemId' => 'item-care-1', 'description' => 'Care plan services for careplansite.com'],
                    ],
                ],
            ],
        );

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 60, itemRegex: '/care plan/i');

        $site->refresh();
        expect($site->care_plan_enabled)->toBeTrue()
            ->and($stats['sites_set_true'])->toBe(1)
            ->and($stats['sites_set_false'])->toBe(0)
            ->and($stats['care_plan_items_count'])->toBe(1)
            ->and($stats['active_care_plan_domains'])->toBe(1);
    });

    it('NEVER touches care_plan_enabled for a site with a non-null care_plan_override, regardless of invoice data', function () {
        $customer = BillComCustomer::create(['id' => '0cuOVERRIDE1', 'name' => 'Override Client', 'archived' => false]);

        // Override says "on" (true), but invoice data this run would compute
        // shouldBeOnPlan=false (no matching domain/customer) — if the sync
        // incorrectly respected the invoice data it would flip this to false.
        $overriddenOn = Site::factory()->create([
            'domain' => 'override-on.com',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => true,
            'care_plan_override' => true,
        ]);

        // Override says "off" (false), but invoice data this run WOULD match
        // (domain appears in a care-plan line item) — if the sync incorrectly
        // respected the invoice data it would flip this to true.
        $overriddenOff = Site::factory()->create([
            'domain' => 'override-off.com',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => false,
            'care_plan_override' => false,
        ]);

        $client = billComClientMock(
            items: [
                ['id' => 'item-care-1', 'name' => 'Care Plan - Annual'],
            ],
            invoices: [
                [
                    'customerId' => $customer->id,
                    'invoiceNumber' => 'INV-4004',
                    'invoiceDate' => '2026-08-15',
                    'invoiceLineItems' => [
                        // Only override-off.com's domain is in the active set;
                        // override-on.com's domain never appears anywhere.
                        ['itemId' => 'item-care-1', 'description' => 'Care plan for override-off.com'],
                    ],
                ],
            ],
        );

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 60, itemRegex: '/care plan/i');

        $overriddenOn->refresh();
        $overriddenOff->refresh();

        expect($overriddenOn->care_plan_enabled)->toBeTrue() // unchanged, NOT flipped to false
            ->and($overriddenOff->care_plan_enabled)->toBeFalse() // unchanged, NOT flipped to true
            ->and($stats['sites_skipped_due_to_override'])->toBe(2)
            ->and($stats['sites_set_true'])->toBe(0)
            ->and($stats['sites_set_false'])->toBe(0);
    });

    it('flips care_plan_enabled back to false when a previously-enabled site no longer has qualifying invoice data', function () {
        $customer = BillComCustomer::create(['id' => '0cuLAPSED1', 'name' => 'Lapsed Client', 'archived' => false]);

        $site = Site::factory()->create([
            'domain' => 'lapsed-careplan.com',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => true, // was on
            'care_plan_override' => null,
        ]);

        // Care-plan Item exists, but no invoice this window references it
        // for this site/customer (only another client's) — so neither the
        // domain set nor the customer fallback set contains this site.
        $client = billComClientMock(
            items: [
                ['id' => 'item-care-1', 'name' => 'Care Plan - Monthly'],
            ],
            invoices: [billComSingleLineInvoice('0cuOTHER1', 'Care plan for still-paying.example.com', 'item-care-1')],
        );

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 60, itemRegex: '/care plan/i');

        $site->refresh();
        expect($site->care_plan_enabled)->toBeFalse() // confirmed: NOT additive-only, sync actively demotes
            ->and($stats['sites_set_false'])->toBe(1)
            ->and($stats['sites_set_true'])->toBe(0)
            ->and($stats['sites_skipped_due_to_override'])->toBe(0);

        // Logged like the site page's toggle, so client reports know when
        // coverage ended, but never mirrored to the client's wp-admin.
        $log = ActionLog::query()->where('site_id', $site->id)->where('action_type', ActionLog::TYPE_CARE_PLAN_TOGGLED)->sole();
        expect($log->details)->toMatchArray(['previous' => true, 'now' => false, 'source' => 'bill_com'])
            ->and($log->companion_pushed_at)->toBeNull();
    });
});

/**
 * One invoice with one line item — enough for the domain-matching cases below.
 */
function billComSingleLineInvoice(string $customerId, string $description, string $itemId = 'item-1', string $invoiceNumber = 'INV-9001'): array
{
    return [
        'customerId' => $customerId,
        'invoiceNumber' => $invoiceNumber,
        'invoiceDate' => '2026-08-01',
        'invoiceLineItems' => [
            ['itemId' => $itemId, 'description' => $description],
        ],
    ];
}

describe('CustomerSyncService::sync() domain normalization', function () {
    it('links a site stored as www.example.com from a line that writes it with a scheme and www.', function () {
        $site = Site::factory()->create(['domain' => 'www.example.com', 'bill_com_customer_id' => null]);

        $client = billComClientMock(
            customers: [['id' => '0cuWWW1', 'name' => 'Example Client', 'archived' => false]],
            invoices: [billComSingleLineInvoice('0cuWWW1', 'http://www.example.com - WordPress Care Plan')],
        );

        $stats = (new CustomerSyncService($client))->sync(windowDays: 365);

        $site->refresh();
        expect($site->bill_com_customer_id)->toBe('0cuWWW1')
            ->and($site->bill_com_linked_via_invoice)->toBe('INV-9001')
            ->and($stats['sites_linked'])->toBe(1)
            ->and($stats['unmatched_domains'])->toBe([])
            ->and($stats['domain_collisions'])->toBe([]);
    });

    it('links a site stored as www.example.org from a line that names the bare domain', function () {
        $site = Site::factory()->create(['domain' => 'www.example.org', 'bill_com_customer_id' => null]);

        $client = billComClientMock(
            customers: [['id' => '0cuWWW2', 'name' => 'Example Org', 'archived' => false]],
            invoices: [billComSingleLineInvoice('0cuWWW2', 'Website hosting for example.org')],
        );

        $stats = (new CustomerSyncService($client))->sync(windowDays: 365);

        expect($site->refresh()->bill_com_customer_id)->toBe('0cuWWW2')
            ->and($stats['sites_linked'])->toBe(1)
            ->and($stats['unmatched_domains'])->toBe([]);
    });

    it('links a site on a TLD outside the static allow-list because a non-archived site uses that TLD', function () {
        $site = Site::factory()->create(['domain' => 'example.tv', 'bill_com_customer_id' => null]);

        $client = billComClientMock(
            customers: [['id' => '0cuTV1', 'name' => 'Example TV', 'archived' => false]],
            invoices: [billComSingleLineInvoice('0cuTV1', 'Website hosting for example.tv')],
        );

        $stats = (new CustomerSyncService($client))->sync(windowDays: 365);

        expect($site->refresh()->bill_com_customer_id)->toBe('0cuTV1')
            ->and($stats['sites_linked'])->toBe(1);
    });

    it('lists a domain only an archived site has under archived_site_domains, not unmatched, and never links it', function () {
        $archived = Site::factory()->archived()->create(['domain' => 'www.example.net', 'bill_com_customer_id' => null]);

        $client = billComClientMock(
            customers: [['id' => '0cuARCH1', 'name' => 'Former Client', 'archived' => false]],
            invoices: [billComSingleLineInvoice('0cuARCH1', 'Hosting for example.net and missing-example.com')],
        );

        $stats = (new CustomerSyncService($client))->sync(windowDays: 365);

        $archived = Site::withoutGlobalScope('notArchived')->find($archived->id);
        expect($archived->bill_com_customer_id)->toBeNull()
            ->and($stats['archived_site_domains'])->toBe(['example.net' => 1])
            ->and($stats['unmatched_domains'])->toBe(['missing-example.com' => 1])
            ->and($stats['sites_linked'])->toBe(0);
    });

    it('prefers the exact domain when two active sites normalize to the same key, and counts the collision', function () {
        $apex = Site::factory()->create(['domain' => 'example.com', 'bill_com_customer_id' => null]);
        $www = Site::factory()->create(['domain' => 'www.example.com', 'bill_com_customer_id' => null]);

        $client = billComClientMock(
            customers: [['id' => '0cuDUP1', 'name' => 'Duplicate Client', 'archived' => false]],
            invoices: [billComSingleLineInvoice('0cuDUP1', 'Website hosting for example.com')],
        );

        $stats = (new CustomerSyncService($client))->sync(windowDays: 365);

        expect($apex->refresh()->bill_com_customer_id)->toBe('0cuDUP1')
            ->and($www->refresh()->bill_com_customer_id)->toBeNull()
            ->and($stats['sites_linked'])->toBe(1)
            ->and($stats['domain_collisions'])->toBe(['example.com' => 2]);
    });
});

describe('CarePlanSyncService::sync() domain normalization', function () {
    it('flips care_plan_enabled on for a site stored as www.example.com when the care-plan line writes it with a scheme and www.', function () {
        $customer = BillComCustomer::create(['id' => '0cuCPWWW1', 'name' => 'Example Client', 'archived' => false]);
        $site = Site::factory()->create([
            'domain' => 'www.example.com',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => false,
            'care_plan_override' => null,
        ]);

        $client = billComClientMock(
            items: [['id' => 'item-care-1', 'name' => 'WordPress Care Plan']],
            invoices: [billComSingleLineInvoice($customer->id, 'http://www.example.com - WordPress Care Plan', 'item-care-1')],
        );

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 60, itemRegex: '/care plan/i');

        expect($site->refresh()->care_plan_enabled)->toBeTrue()
            ->and($stats['sites_set_true'])->toBe(1)
            ->and($stats['active_care_plan_domains'])->toBe(1)
            ->and($stats['unmatched_care_plan_domains'])->toBe([])
            ->and($stats['domain_collisions'])->toBe([]);
    });

    it('flips care_plan_enabled on for a .law site, a TLD only recognised because a non-archived site uses it', function () {
        $customer = BillComCustomer::create(['id' => '0cuCPLAW1', 'name' => 'Example Law', 'archived' => false]);
        $site = Site::factory()->create([
            'domain' => 'example.law',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => false,
            'care_plan_override' => null,
        ]);

        $client = billComClientMock(
            items: [['id' => 'item-care-1', 'name' => 'Care Plan - Monthly']],
            invoices: [billComSingleLineInvoice($customer->id, 'Care plan services for example.law', 'item-care-1')],
        );

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 60, itemRegex: '/care plan/i');

        expect($site->refresh()->care_plan_enabled)->toBeTrue()
            ->and($stats['care_plan_lineitems_without_domain'])->toBe(0)
            ->and($stats['unmatched_care_plan_domains'])->toBe([]);
    });

    it('lists a care-plan domain only an archived site has under archived_care_plan_domains, keeping truly unknown ones unmatched', function () {
        $customer = BillComCustomer::create(['id' => '0cuCPARCH1', 'name' => 'Former Client', 'archived' => false]);
        Site::factory()->archived()->create([
            'domain' => 'example.net',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => false,
            'care_plan_override' => null,
        ]);

        $client = billComClientMock(
            items: [['id' => 'item-care-1', 'name' => 'Care Plan - Monthly']],
            invoices: [billComSingleLineInvoice($customer->id, 'Care plan for www.example.net and missing-example.org', 'item-care-1')],
        );

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 60, itemRegex: '/care plan/i');

        expect($stats['archived_care_plan_domains'])->toBe(['example.net' => 1])
            ->and($stats['unmatched_care_plan_domains'])->toBe(['missing-example.org' => 1])
            ->and($stats['sites_set_true'])->toBe(0);
    });

    it('flags only the exact-match site when two active sites normalize to the same domain, and counts the collision', function () {
        $customer = BillComCustomer::create(['id' => '0cuCPDUP1', 'name' => 'Duplicate Client', 'archived' => false]);
        $apex = Site::factory()->create([
            'domain' => 'example.org',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => false,
            'care_plan_override' => null,
        ]);
        $www = Site::factory()->create([
            'domain' => 'www.example.org',
            'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => false,
            'care_plan_override' => null,
        ]);

        $client = billComClientMock(
            items: [['id' => 'item-care-1', 'name' => 'Care Plan - Monthly']],
            invoices: [billComSingleLineInvoice($customer->id, 'Care plan for example.org', 'item-care-1')],
        );

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 60, itemRegex: '/care plan/i');

        expect($apex->refresh()->care_plan_enabled)->toBeTrue()
            ->and($www->refresh()->care_plan_enabled)->toBeFalse()
            ->and($stats['sites_set_true'])->toBe(1)
            ->and($stats['domain_collisions'])->toBe(['example.org' => 2])
            ->and($stats['unmatched_care_plan_domains'])->toBe([]);
    });
});

describe('CarePlanSyncService::sync() refuses answers that look wrong', function () {
    /** $count linked sites currently on a care plan, none of them on this run's invoices. */
    function billComSitesOnPlan(int $count, string $prefix): array
    {
        $customer = BillComCustomer::create(['id' => "0cu{$prefix}", 'name' => 'Acme Corp', 'archived' => false]);

        return collect(range(1, $count))->map(fn (int $i) => Site::factory()->create([
            'domain' => "{$prefix}-{$i}.example.com", 'bill_com_customer_id' => $customer->id,
            'care_plan_enabled' => true, 'care_plan_override' => null,
        ]))->all();
    }

    it('changes nothing when Bill.com returns no invoices, no items, or no care-plan items', function (array $items, array $invoices, string $message) {
        $sites = billComSitesOnPlan(5, 'empty-'.md5($message));
        $client = billComClientMock(items: $items, invoices: $invoices);

        expect(fn () => (new CarePlanSyncService($client))->sync(windowDays: 400, itemRegex: '/care plan/i'))
            ->toThrow(CarePlanSyncAborted::class, $message);

        foreach ($sites as $site) {
            expect($site->refresh()->care_plan_enabled)->toBeTrue();
        }
        expect(ActionLog::query()->where('action_type', ActionLog::TYPE_CARE_PLAN_TOGGLED)->exists())->toBeFalse()
            ->and(BillComCarePlanItem::query()->exists())->toBeFalse();
    })->with([
        'no invoices' => [[['id' => 'item-care-1', 'name' => 'Care Plan - Monthly']], [], 'returned no invoices'],
        'no items' => [[], [billComSingleLineInvoice('0cuX', 'Care plan for other.example.com')], 'returned no items'],
        'no care-plan items' => [[['id' => 'item-hosting', 'name' => 'Hosting']], [billComSingleLineInvoice('0cuX', 'Hosting for other.example.com', 'item-hosting')], 'No Bill.com item matches'],
    ]);

    it('refuses to switch off more sites at once than the configured limit, unless told to', function () {
        $sites = billComSitesOnPlan(10, 'mass-off');
        $client = billComClientMock(
            items: [['id' => 'item-care-1', 'name' => 'Care Plan - Monthly']],
            invoices: [billComSingleLineInvoice('0cuOTHER', 'Care plan for unrelated.example.com', 'item-care-1')],
        );

        expect(fn () => (new CarePlanSyncService($client))->sync(windowDays: 400, itemRegex: '/care plan/i'))
            ->toThrow(CarePlanSyncAborted::class, 'would switch 10 of 10 care-plan sites off');
        expect(collect($sites)->every(fn (Site $site) => $site->refresh()->care_plan_enabled))->toBeTrue();

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 400, itemRegex: '/care plan/i', allowMassOff: true);
        expect($stats['sites_set_false'])->toBe(10)
            ->and(collect($sites)->every(fn (Site $site) => ! $site->refresh()->care_plan_enabled))->toBeTrue();
    });

    it('still switches off a few sites, within the configured share', function () {
        config(['clockwork.bill_com.care_plan_max_off_count' => 1, 'clockwork.bill_com.care_plan_max_off_share' => 0.25]);
        $sites = billComSitesOnPlan(8, 'few-off');
        // Six of the eight are still invoiced; two lapsed (2 <= 25% of 8).
        $invoices = collect(array_slice($sites, 0, 6))->map(fn (Site $site, int $i) => billComSingleLineInvoice('0cuOTHER', "Care plan for {$site->domain}", 'item-care-1', 'INV-'.$i))->all();
        $client = billComClientMock(items: [['id' => 'item-care-1', 'name' => 'Care Plan - Monthly']], invoices: $invoices);

        $stats = (new CarePlanSyncService($client))->sync(windowDays: 400, itemRegex: '/care plan/i');

        expect($stats['sites_set_false'])->toBe(2);
    });
});
