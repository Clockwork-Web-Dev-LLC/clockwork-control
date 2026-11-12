<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Modules\ClientManagement\Models\Client;
use Modules\ClientReports\Mail\ClientReportMail;
use Modules\ClientReports\Models\ClientReport;
use Modules\ClientReports\Models\ClientReportSchedule;
use Modules\ClientReports\Services\ClientReportCompiler;
use Modules\ClientReports\Services\ReportRecipientsSyncService;
use Modules\ClientReports\Services\ScheduledReportRunner;
use Modules\ClientReports\Services\UnsentReportRecipients;
use Modules\ClientReports\Support\ReportState;
use Modules\ClientReports\Support\ReviewReasonCategories;

/*
| A report is compiled on the 1st and sent when an operator approves it,
| often days later. Whatever changes who it should go to in between has to
| reach the waiting copy: a recipient edit from any side, or the site
| changing client.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-03 09:00:00'));
    Mail::fake();
});

/** A care-plan site with a schedule to $recipients and a clean, unsent November report compiled for them. */
function recipientChangeReport(string $domain, array $recipients, array $siteAttributes = []): ClientReport
{
    $site = Site::factory()->carePlan()->create(array_merge([
        'domain' => $domain, 'hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM, 'backup_relay_enabled' => false,
        'companion_installed' => false, 'uptime_last_checked_at' => now(), 'created_at' => now()->subYear(),
    ], $siteAttributes));
    cleanSecurityScans($site);
    $schedule = ClientReportSchedule::create([
        'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
        'recipients' => $recipients, 'is_enabled' => true, 'last_sent_at' => Carbon::parse('2026-11-01 07:00'),
        'next_run_at' => Carbon::parse('2027-01-01'), 'recipients_changed_at' => Carbon::parse('2026-10-01'),
    ]);

    return ClientReport::create([
        'site_id' => $site->id, 'schedule_id' => $schedule->id, 'title' => 'Maintenance Report (Nov 2026)',
        'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
        'sections_data' => ['meta' => ['schema_version' => ClientReportCompiler::SCHEMA_VERSION]],
        'client_email' => implode(', ', $recipients), 'status' => ClientReport::STATUS_GENERATED,
    ]);
}

function recipientChangeSendAllReady($test): void
{
    $test->actingAs(User::factory()->create())
        ->post(route('client-reports.send-many'), ['scope' => 'ready', 'period' => '2026-11']);
}

describe('a recipient edit reaches the reports waiting to be sent', function () {
    it('drops a recipient the client removed in wp-admin from a report compiled before the edit', function () {
        $report = recipientChangeReport('wp-removed.test', ['a@wp-removed.test', 'b@wp-removed.test']);

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($report->site, [
            'client_notifications' => [
                'report_recipients' => ['a@wp-removed.test'],
                'report_frequency' => 'monthly',
                'report_enabled' => true,
                'report_recipients_updated_at' => Carbon::parse('2026-12-02 15:00')->toIso8601String(),
                'report_recipients_updated_by' => 'wp_admin',
            ],
        ]);

        expect($report->schedule->refresh()->recipients)->toBe(['a@wp-removed.test'])
            ->and($report->refresh()->client_email)->toBe('a@wp-removed.test');

        recipientChangeSendAllReady($this);

        Mail::assertSent(ClientReportMail::class, 1);
        Mail::assertSent(ClientReportMail::class, fn (ClientReportMail $mail) => $mail->hasTo('a@wp-removed.test'));
        expect($report->refresh()->sent_to)->toBe(['a@wp-removed.test']);
    });

    it('follows a CSV import that replaces the recipients', function () {
        $report = recipientChangeReport('csv-replaced.test', ['old@csv-replaced.test']);
        $csv = tempnam(sys_get_temp_dir(), 'recipient-change').'.csv';
        file_put_contents($csv, "Website,Report email\ncsv-replaced.test,new@csv-replaced.test\n");

        $this->artisan('clockwork:import-report-recipients', ['path' => $csv, '--apply' => true, '--replace' => true])
            ->assertSuccessful();

        expect($report->refresh()->client_email)->toBe('new@csv-replaced.test');
    });

    it('leaves an unsent report with nobody to send to when the schedule\'s list is emptied', function () {
        $report = recipientChangeReport('emptied.test', ['a@emptied.test', 'b@emptied.test']);

        $this->actingAs(User::factory()->create())
            ->put(route('client-reports.schedules.update', $report->schedule), [
                'frequency' => 'monthly', 'delivery_mode' => 'draft', 'recipients' => '', 'is_enabled' => '1',
            ])
            ->assertRedirect(route('client-reports.schedules.index'));

        expect($report->refresh()->client_email)->toBeNull()
            ->and($report->recipientsToSend())->toBe([]);

        recipientChangeSendAllReady($this);

        Mail::assertNothingSent();
        expect($report->refresh()->status)->toBe(ClientReport::STATUS_GENERATED);
    });

    it('keeps who already has a partly sent report and owes it only to the new list', function () {
        $report = recipientChangeReport('partly.test', ['a@partly.test', 'b@partly.test']);
        $report->update(['sent_to' => ['a@partly.test']]);

        $report->schedule->update(['recipients' => ['a@partly.test', 'c@partly.test']]);

        expect($report->refresh()->sent_to)->toBe(['a@partly.test'])
            ->and($report->recipientsToSend())->toBe(['c@partly.test']);
    });

    it('never touches a report that has already been sent', function () {
        $report = recipientChangeReport('sent-already.test', ['a@sent-already.test']);
        $report->update(['status' => ClientReport::STATUS_SENT, 'sent_to' => ['a@sent-already.test'], 'sent_at' => now()]);

        $report->schedule->update(['recipients' => ['z@sent-already.test']]);

        expect($report->refresh()->client_email)->toBe('a@sent-already.test');
    });
});

describe('a site changing client holds its reports for a recipient check', function () {
    it('flags the schedule and holds the unsent report when the site is assigned to another client', function () {
        $clientA = Client::factory()->create(['email' => 'jane@client-a.test', 'additional_emails' => []]);
        $clientB = Client::factory()->create(['name' => 'Acme Corp', 'email' => 'joe@client-b.test', 'additional_emails' => []]);
        $report = recipientChangeReport('moved.test', ['jane@client-a.test'], ['client_id' => $clientA->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('clients.assign-site', $clientB), ['site_id' => $report->site_id])
            ->assertSessionHas('status', fn (string $message) => str_contains($message, '1 report schedule still sends to the earlier contacts'));

        $schedule = $report->schedule->refresh();
        expect($schedule->recipients_review_reason)->toBe(ClientReportSchedule::REVIEW_CLIENT_CHANGED)
            // Nothing is guessed: the list is left for the operator to fix.
            ->and($schedule->recipients)->toBe(['jane@client-a.test'])
            ->and(ReportState::of($report->refresh()))->toBe(ReportState::NEEDS_REVIEW)
            ->and(ReviewReasonCategories::forReasons(ReportState::reasons($report)))->toBe([ReviewReasonCategories::RECIPIENTS]);

        recipientChangeSendAllReady($this);
        Mail::assertNothingSent();

        // The operator sees it on the schedule list and on the schedule itself.
        $this->get(route('client-reports.schedules.index', ['show' => 'check_recipients']))
            ->assertOk()->assertSee('moved.test')->assertSee('Check recipients');
        $this->get(route('client-reports.schedules.edit', $schedule))
            ->assertOk()->assertSee('changed after the report recipients were set');

        // Saving the schedule is the check: the flag clears and the report follows the saved list.
        $this->put(route('client-reports.schedules.update', $schedule), [
            'frequency' => 'monthly', 'delivery_mode' => 'auto', 'recipients' => 'joe@client-b.test', 'is_enabled' => '1',
        ])->assertRedirect(route('client-reports.schedules.index'));

        expect($schedule->refresh()->recipients_review_reason)->toBeNull()
            ->and($report->refresh()->client_email)->toBe('joe@client-b.test')
            ->and(ReportState::of($report))->toBe(ReportState::READY);
    });

    it('flags the schedule when the site is unassigned, and when its client is deleted', function () {
        $client = Client::factory()->create(['email' => 'jane@unassigned.test', 'additional_emails' => []]);
        $unassigned = recipientChangeReport('unassigned.test', ['jane@unassigned.test'], ['client_id' => $client->id]);
        $this->actingAs(User::factory()->create())
            ->post(route('clients.unassign-site', [$client, $unassigned->site_id]));
        expect($unassigned->schedule->refresh()->needsRecipientReview())->toBeTrue();

        $doomed = Client::factory()->create(['email' => 'jane@deleted.test', 'additional_emails' => []]);
        $orphaned = recipientChangeReport('deleted-client.test', ['jane@deleted.test'], ['client_id' => $doomed->id]);
        $this->delete(route('clients.destroy', $doomed));
        expect($orphaned->schedule->refresh()->needsRecipientReview())->toBeTrue()
            ->and(ReportState::of($orphaned->refresh()))->toBe(ReportState::NEEDS_REVIEW);
    });

    it('flags every site of a client whose contact addresses change, and the sites a client edit moves', function () {
        $client = Client::factory()->create(['name' => 'Jane Doe', 'email' => 'old@contacts.test', 'additional_emails' => []]);
        $other = Client::factory()->create(['email' => 'someone@other.test', 'additional_emails' => []]);
        $kept = recipientChangeReport('kept.test', ['old@contacts.test'], ['client_id' => $client->id]);
        $dropped = recipientChangeReport('dropped.test', ['old@contacts.test'], ['client_id' => $client->id]);
        $taken = recipientChangeReport('taken.test', ['someone@other.test'], ['client_id' => $other->id]);

        $this->actingAs(User::factory()->create())
            ->put(route('clients.update', $client), [
                'name' => 'Jane Doe', 'email' => 'new@contacts.test',
                'site_ids' => [$kept->site_id, $taken->site_id],
            ])
            ->assertSessionHas('status', fn (string $message) => str_contains($message, '3 report schedules still send to the earlier contacts'));

        foreach ([$kept, $dropped, $taken] as $report) {
            expect($report->schedule->refresh()->needsRecipientReview())->toBeTrue()
                ->and(ReportState::of($report->refresh()))->toBe(ReportState::NEEDS_REVIEW);
        }
    });

    it('asks for no check when the schedule already sends to exactly the new client\'s contacts, or the client edit changed no address', function () {
        $client = Client::factory()->create(['name' => 'Jane Doe', 'email' => 'jane@same.test', 'additional_emails' => ['office@same.test']]);
        $matching = recipientChangeReport('matching.test', ['Office@same.test', 'jane@same.test']);
        $own = recipientChangeReport('own.test', ['jane@same.test', 'office@same.test'], ['client_id' => $client->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('clients.assign-site', $client), ['site_id' => $matching->site_id])
            ->assertSessionHas('status', "Assigned matching.test to {$client->name}.");
        $this->put(route('clients.update', $client), [
            'name' => 'Jane D. Doe', 'email' => 'jane@same.test', 'additional_emails' => 'office@same.test', 'phone' => '555-0100',
        ]);

        expect($matching->schedule->refresh()->needsRecipientReview())->toBeFalse()
            ->and($own->schedule->refresh()->needsRecipientReview())->toBeFalse()
            ->and(ReportState::of($matching->refresh()))->toBe(ReportState::READY);
    });

    it('holds a hand-generated report addressed to someone other than the site\'s new contacts', function () {
        $client = Client::factory()->create(['email' => 'joe@hand.test', 'additional_emails' => []]);
        $site = Site::factory()->carePlan()->create(['domain' => 'hand.test']);
        $report = ClientReport::create([
            'site_id' => $site->id, 'title' => 'Maintenance Report (Nov 2026)', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'sections_data' => ['meta' => ['schema_version' => ClientReportCompiler::SCHEMA_VERSION]],
            'client_email' => 'previous@hand.test', 'status' => ClientReport::STATUS_GENERATED,
        ]);

        $this->actingAs(User::factory()->create())
            ->post(route('clients.assign-site', $client), ['site_id' => $site->id]);

        expect(ReportState::reasons($report->refresh()))->toBe([UnsentReportRecipients::REPORT_CLIENT_CHANGED])
            ->and(ReportState::of($report))->toBe(ReportState::NEEDS_REVIEW);
    });

    it('holds whatever a flagged schedule compiles, and sends nothing by itself, until the recipients are checked', function () {
        clientReportsSendThemselves();
        $report = recipientChangeReport('flagged-run.test', ['jane@flagged-run.test']);
        $schedule = $report->schedule;
        app(UnsentReportRecipients::class)->flagSchedule($schedule, ClientReportSchedule::REVIEW_CLIENT_CHANGED);

        // The monthly run (the schedule has sent before, so a clean report would go out by itself).
        $run = app(ScheduledReportRunner::class)->run($schedule->refresh());
        expect($run->held())->toBeTrue()
            ->and($run->heldReasons)->toContain(ClientReportSchedule::REVIEW_CLIENT_CHANGED);

        // Recompiling the held copy doesn't drop the reason.
        $again = app(ScheduledReportRunner::class)->recompile($run->report);
        expect($again->heldReasons)->toContain(ClientReportSchedule::REVIEW_CLIENT_CHANGED)
            ->and(ReportState::of($again->report))->toBe(ReportState::NEEDS_REVIEW);

        Mail::assertNothingSent();
    });

    it('does not finish a partly sent report by itself while the recipients wait for a check', function () {
        clientReportsSendThemselves();
        $report = recipientChangeReport('flagged-partial.test', ['a@flagged-partial.test', 'b@flagged-partial.test']);
        $report->update(['sent_to' => ['a@flagged-partial.test']]);
        app(UnsentReportRecipients::class)->flagSchedule($report->schedule, ClientReportSchedule::REVIEW_CLIENT_CHANGED);

        $run = app(ScheduledReportRunner::class)->run($report->schedule->refresh());

        expect($run->held())->toBeTrue()
            ->and($report->refresh()->sent_to)->toBe(['a@flagged-partial.test']);
        Mail::assertNothingSent();
    });
});

describe('a wp-admin edit whose time can\'t be used', function () {
    it('holds the reports for a person instead of pushing Control\'s list over the edit', function (?string $stamp) {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $report = recipientChangeReport('no-stamp-'.md5((string) $stamp).'.test', ['a@stamp.test', 'b@stamp.test'], ['companion_installed' => true, 'companion_secret' => 'secret']);
        $cn = [
            'report_recipients' => ['a@stamp.test'],
            'report_frequency' => 'monthly',
            'report_enabled' => true,
            'report_recipients_updated_by' => 'wp_admin',
        ];
        if ($stamp !== null) {
            $cn['report_recipients_updated_at'] = $stamp;
        }

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($report->site, ['client_notifications' => $cn]);

        $schedule = $report->schedule->refresh();
        expect($schedule->recipients)->toBe(['a@stamp.test', 'b@stamp.test'])
            ->and($schedule->recipients_review_reason)->toBe(ClientReportSchedule::REVIEW_WORDPRESS_DIFFERS)
            ->and(ReportState::of($report->refresh()))->toBe(ReportState::NEEDS_REVIEW);
        // WordPress keeps what the client saved until someone decides.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/client-notifications'));
    })->with([
        'no stamp' => [null],
        'garbled stamp' => ['yesterday-ish'],
        'stamp from the future' => [Carbon::parse('2031-01-01')->toIso8601String()],
    ]);

    it('asks for nothing when WordPress already shows the same recipients', function () {
        $report = recipientChangeReport('same-no-stamp.test', ['a@same.test']);

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($report->site, ['client_notifications' => [
            'report_recipients' => ['a@same.test'], 'report_frequency' => 'monthly', 'report_enabled' => true,
            'report_recipients_updated_by' => 'wp_admin',
        ]]);

        expect($report->schedule->refresh()->needsRecipientReview())->toBeFalse();
    });
});
