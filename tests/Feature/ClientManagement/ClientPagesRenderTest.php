<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\ClientManagement\Database\Factories\ClientFactory;
use Modules\ClientReports\Models\ClientReport;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

// Both pages used to @include a non-existent `client-reports::_tabs` partial
// and 500'd on every request.
describe('Client pages', function () {
    beforeEach(function () {
        $this->mockIssueCounterZero();
        $server = Server::factory()->create();
        Site::factory()->spinupwp()->create(['server_id' => $server->id]);
    });

    it('renders the clients index', function () {
        $client = ClientFactory::new()->create(['name' => 'Aslan Example']);

        $this->actingAs(User::factory()->create())
            ->get(route('clients.index'))
            ->assertOk()
            ->assertSee('Aslan Example')
            ->assertDontSee('&amp;amp;', false);
    });

    it('renders a client detail page', function () {
        $client = ClientFactory::new()->create(['name' => 'Tumnus Example']);

        $this->actingAs(User::factory()->create())
            ->get(route('clients.show', $client))
            ->assertOk()
            ->assertSee('Tumnus Example');
    });

    it('lists the client\'s reports, including one for a site archived since', function () {
        $client = ClientFactory::new()->create(['name' => 'Jane Doe']);
        $site = Site::factory()->create(['domain' => 'history.example.com', 'client_id' => $client->id]);
        $archived = Site::factory()->create(['domain' => 'gone.example.com', 'client_id' => $client->id]);
        foreach ([[$site, 'October report'], [$archived, 'September report']] as [$reportSite, $title]) {
            ClientReport::create([
                'site_id' => $reportSite->id, 'title' => $title, 'period_start' => '2026-09-01', 'period_end' => '2026-09-30',
                'sections_data' => ['meta' => []], 'status' => ClientReport::STATUS_SENT,
            ]);
        }
        $archived->forceFill(['archived_at' => now()])->save();

        expect(ClientReport::query()->where('client_id', $client->id)->count())->toBe(2);

        $this->actingAs(User::factory()->create())
            ->get(route('clients.show', $client))
            ->assertOk()
            ->assertSee('October report')
            ->assertSee('September report')
            ->assertSee('gone.example.com');
    });

    it('keeps a sent report with the client who got it when the site moves on', function () {
        $first = ClientFactory::new()->create(['email' => 'jane@first.example', 'additional_emails' => []]);
        $second = ClientFactory::new()->create(['email' => 'joe@second.example', 'additional_emails' => []]);
        $site = Site::factory()->create(['client_id' => $first->id]);
        $sent = ClientReport::create(['site_id' => $site->id, 'title' => 'Sent', 'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'sections_data' => ['meta' => []], 'status' => ClientReport::STATUS_SENT, 'sent_to' => ['jane@first.example']]);
        $unsent = ClientReport::create(['site_id' => $site->id, 'title' => 'Unsent', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'sections_data' => ['meta' => []], 'status' => ClientReport::STATUS_GENERATED]);

        $this->actingAs(User::factory()->create())
            ->post(route('clients.assign-site', $second), ['site_id' => $site->id]);

        expect($sent->refresh()->client_id)->toBe($first->id)
            ->and($unsent->refresh()->client_id)->toBe($second->id);
    });

    it('fills in the client of reports created before it was recorded', function () {
        $client = ClientFactory::new()->create();
        $site = Site::factory()->create(['client_id' => $client->id]);
        $report = ClientReport::create(['site_id' => $site->id, 'title' => 'Old', 'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'sections_data' => ['meta' => []], 'status' => ClientReport::STATUS_SENT]);
        DB::table('client_reports')->where('id', $report->id)->update(['client_id' => null]);

        (require base_path('modules/ClientManagement/database/migrations/2026_11_11_130300_backfill_client_id_on_client_reports.php'))->up();

        expect($report->refresh()->client_id)->toBe($client->id);
    });
});
