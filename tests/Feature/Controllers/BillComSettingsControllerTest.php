<?php

use App\Models\ActionLog;
use App\Models\Site;
use App\Models\User;
use App\Support\CredentialResolver;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Modules\BillCom\BillComCarePlanItem;
use Modules\BillCom\BillComClient;
use Modules\BillCom\BillComCustomer;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

beforeEach(function () {
    $this->mockIssueCounterZero();
});

describe('auth gate', function () {
    it('redirects unauthenticated users away from the bill-com settings screen', function () {
        $this->get(route('settings.bill-com.index'))
            ->assertRedirect(route('login'));
    });
});

describe('Bill.com settings screen (GET /settings/bill-com)', function () {
    it('renders the bill-com settings screen with sync status and site metrics', function () {
        $user = User::factory()->create();

        BillComCustomer::create([
            'id' => '0cuTEST1',
            'name' => 'Acme Corporation',
            'archived' => false,
        ]);

        BillComCarePlanItem::create([
            'id' => '0iiPLAN1',
            'name' => 'Monthly Care Plan Standard',
            'price' => 199.00,
            'is_care_plan' => true,
        ]);

        Site::factory()->create([
            'bill_com_customer_id' => '0cuTEST1',
        ]);

        ActionLog::create([
            'action_type' => ActionLog::TYPE_BILL_COM_SYNC,
            'status' => 'success',
            'summary' => 'Synced 1 customers and 1 sites',
            'ran_at' => now(),
        ]);

        $response = $this->actingAs($user)
            ->get(route('settings.bill-com.index'));

        $response->assertOk()
            ->assertSee('Bill.com sync')
            ->assertSee('Bill.com customers cached locally')
            ->assertSee('Monthly Care Plan Standard')
            ->assertSee('Synced 1 customers and 1 sites');
    });

    it('prevents customer sync if credentials are not configured', function () {
        $user = User::factory()->create();
        config(['clockwork.bill_com.org_id' => '']);

        $response = $this->actingAs($user)
            ->post(route('settings.bill-com.run-customer-sync'));

        $response->assertRedirect()
            ->assertSessionHas('bill_com_error', 'Bill.com credentials are not configured. Save them under Settings or set CLOCKWORK_BILL_COM_* in .env first.');
    });

    it('prevents care plan sync if credentials are not configured', function () {
        $user = User::factory()->create();
        config(['clockwork.bill_com.org_id' => '']);

        $response = $this->actingAs($user)
            ->post(route('settings.bill-com.run-care-plan-sync'));

        $response->assertRedirect()
            ->assertSessionHas('bill_com_error', 'Bill.com credentials are not configured. Save them under Settings or set CLOCKWORK_BILL_COM_* in .env first.');
    });
});

describe('credentials saved in the UI', function () {
    function billComCredentialsSavedInDatabaseOnly(): void
    {
        config(['clockwork.bill_com.username' => '', 'clockwork.bill_com.password' => '', 'clockwork.bill_com.org_id' => '', 'clockwork.bill_com.dev_key' => '', 'clockwork.bill_com.enabled' => false]);
        $resolver = app(CredentialResolver::class);
        foreach (['username' => 'api-user', 'password' => 'secret', 'org_id' => 'org-1', 'dev_key' => 'dev-1', 'enabled' => '1'] as $key => $value) {
            $resolver->put("bill_com.{$key}", $value);
        }
    }

    it('runs the care plan sync with credentials saved in the database and none in .env', function () {
        billComCredentialsSavedInDatabaseOnly();
        $client = Mockery::mock(BillComClient::class);
        $client->shouldReceive('items')->andReturnUsing(function () {
            yield ['id' => 'item-care-1', 'name' => 'Care Plan - Monthly'];
        });
        $client->shouldReceive('invoicesSince')->andReturnUsing(function () {
            yield ['customerId' => '0cuX', 'invoiceNumber' => 'INV-1', 'invoiceDate' => '2026-11-01', 'invoiceLineItems' => [['itemId' => 'item-care-1', 'description' => 'Care plan for paid.example.com']]];
        });
        $this->app->instance(BillComClient::class, $client);

        $this->actingAs(User::factory()->create())
            ->post(route('settings.bill-com.run-care-plan-sync'))
            ->assertSessionHas('bill_com_status', fn (string $m) => str_starts_with($m, 'Care plan sync complete'));
    });

    it('lets the nightly syncs run when Bill.com was switched on in the UI', function () {
        billComCredentialsSavedInDatabaseOnly();

        foreach (['clockwork:sync-bill-customers', 'clockwork:sync-bill-care-plans'] as $command) {
            $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_ends_with((string) $e->command, $command));
            expect($event)->not->toBeNull()
                ->and($event->filtersPass(app()))->toBeTrue();
        }
    });
});
