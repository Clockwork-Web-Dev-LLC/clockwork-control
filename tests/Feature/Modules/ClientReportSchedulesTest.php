<?php

use App\Models\ActionLog;
use App\Models\Site;
use App\Models\SiteSecurityScan;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Modules\ClientManagement\Models\Client;
use Modules\ClientReports\ClientReportsServiceProvider;
use Modules\ClientReports\Console\Commands\SendScheduledClientReports;
use Modules\ClientReports\Mail\ClientReportMail;
use Modules\ClientReports\Models\ClientReport;
use Modules\ClientReports\Models\ClientReportSchedule;
use Modules\ClientReports\Models\ClientReportTemplate;
use Modules\ClientReports\Services\ClientReportCompiler;
use Modules\ClientReports\Services\ClientReportSender;
use Modules\ClientReports\Services\ReportRecipientsSyncService;
use Modules\ClientReports\Services\ScheduledReportRunner;
use Modules\ClientReports\Support\ReportState;
use Tests\Concerns\RendersAuthenticatedPages;

uses(RendersAuthenticatedPages::class);

// Most of these tests cover Automatic schedules emailing clean reports by
// themselves, which needs approval switched off; the approval-on run has
// its own describe block below.
beforeEach(fn () => clientReportsSendThemselves());

/**
 * A care-plan site whose compiled report has nothing to hold for review (no
 * backup source to check, uptime probe running, and enrolled long before any
 * period a test compiles, so no report covers only part of a month).
 */
function reportableSite(array $attributes = []): Site
{
    $site = Site::factory()->carePlan()->create(array_merge(['hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM, 'backup_relay_enabled' => false, 'uptime_last_checked_at' => now(), 'created_at' => now()->subYear()], $attributes));
    cleanSecurityScans($site);

    return $site;
}

/**
 * A clean core-file check last month, so a site whose host can run one isn't
 * also held for "no check ran" when a test is about something else.
 */
function checkedCoreFiles(Site $site): void
{
    SiteSecurityScan::factory()->coreChecksums()->create([
        'site_id' => $site->id,
        'scanned_at' => now()->subMonthNoOverflow()->startOfMonth()->addDays(9),
    ]);
}

it('requires authentication for schedule management routes', function () {
    $site = Site::factory()->create();
    $schedule = ClientReportSchedule::create([
        'site_id' => $site->id,
        'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
        'delivery_mode' => ClientReportSchedule::MODE_AUTO,
        'recipients' => ['client@example.com'],
        'is_enabled' => true,
    ]);

    $this->get(route('client-reports.schedules.index'))->assertRedirect(route('login'));
    $this->get(route('client-reports.schedules.create'))->assertRedirect(route('login'));
    $this->post(route('client-reports.schedules.store'))->assertRedirect(route('login'));
    $this->get(route('client-reports.schedules.edit', $schedule))->assertRedirect(route('login'));
    $this->put(route('client-reports.schedules.update', $schedule))->assertRedirect(route('login'));
    $this->delete(route('client-reports.schedules.destroy', $schedule))->assertRedirect(route('login'));
    $this->patch(route('client-reports.schedules.toggle', $schedule))->assertRedirect(route('login'));
    $this->post(route('client-reports.schedules.send-now', $schedule))->assertRedirect(route('login'));
});

describe('Schedules UI & CRUD', function () {
    it('renders the schedules list including active schedules and unscheduled sites', function () {
        $this->mockIssueCounterZero();
        $user = User::factory()->create();

        $scheduledSite = Site::factory()->create(['domain' => 'scheduled.test', 'care_plan_enabled' => true]);
        $unscheduledSite = Site::factory()->create(['domain' => 'unscheduled.test', 'care_plan_enabled' => true]);

        $schedule = ClientReportSchedule::create([
            'site_id' => $scheduledSite->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['boss@scheduled.test'],
            'is_enabled' => true,
            'next_run_at' => now()->addWeeks(2),
        ]);

        $response = $this->actingAs($user)->get(route('client-reports.schedules.index'));

        $response->assertOk()
            ->assertSee('scheduled.test')
            ->assertSee('boss@scheduled.test')
            ->assertSee('Auto-Send')
            ->assertSee('unscheduled.test')
            ->assertSee('Care-plan sites without a report schedule');
    });

    it('renders the create schedule form with available sites and templates', function () {
        $this->mockIssueCounterZero();
        $user = User::factory()->create();

        $site = Site::factory()->create(['domain' => 'client-site.test']);

        $response = $this->actingAs($user)->get(route('client-reports.schedules.create'));

        $response->assertOk()
            ->assertSee('New Reporting Schedule')
            ->assertSee('client-site.test')
            ->assertSee('Default template');
    });

    it('redirects create form to edit form if site_id query parameter already has a schedule', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create();

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['client@example.com'],
            'is_enabled' => true,
        ]);

        $response = $this->actingAs($user)->get(route('client-reports.schedules.create', ['site_id' => $site->id]));

        $response->assertRedirect(route('client-reports.schedules.edit', $schedule));
    });

    it('stores a new schedule with valid recipients and calculates next_run_at', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create(['domain' => 'new-sched.test']);
        $template = ClientReportTemplate::query()->first();

        $response = $this->actingAs($user)->post(route('client-reports.schedules.store'), [
            'site_id' => $site->id,
            'template_id' => $template?->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => "client1@example.com\nclient2@example.com",
            'is_enabled' => 1,
        ]);

        $response->assertRedirect(route('client-reports.schedules.index'))
            ->assertSessionHas('status', "Reporting schedule for {$site->domain} created successfully.");

        $schedule = ClientReportSchedule::where('site_id', $site->id)->firstOrFail();
        expect($schedule->frequency)->toBe(ClientReportSchedule::FREQUENCY_MONTHLY)
            ->and($schedule->delivery_mode)->toBe(ClientReportSchedule::MODE_AUTO)
            ->and($schedule->recipients)->toBe(['client1@example.com', 'client2@example.com'])
            ->and($schedule->is_enabled)->toBeTrue()
            ->and($schedule->next_run_at)->not->toBeNull()
            ->and($schedule->next_run_at->isFuture())->toBeTrue();
    });

    it('validates that auto delivery mode requires at least one recipient email', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create();

        $response = $this->actingAs($user)->post(route('client-reports.schedules.store'), [
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => '',
        ]);

        $response->assertSessionHasErrors(['recipients']);
        expect(ClientReportSchedule::where('site_id', $site->id)->exists())->toBeFalse();
    });

    it('validates recipient email formatting', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create();

        $response = $this->actingAs($user)->post(route('client-reports.schedules.store'), [
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => 'not-an-email, valid@example.com',
        ]);

        $response->assertSessionHasErrors(['recipients']);
    });

    it('allows draft delivery mode without recipients', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create(['domain' => 'draft-site.test']);

        $response = $this->actingAs($user)->post(route('client-reports.schedules.store'), [
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT,
            'recipients' => '',
            'is_enabled' => 1,
        ]);

        $response->assertRedirect(route('client-reports.schedules.index'));

        $schedule = ClientReportSchedule::where('site_id', $site->id)->firstOrFail();
        expect($schedule->delivery_mode)->toBe(ClientReportSchedule::MODE_DRAFT)
            ->and($schedule->recipients)->toBeEmpty();
    });

    it('updates an existing schedule', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create(['domain' => 'update-sched.test']);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['old@example.com'],
            'is_enabled' => true,
        ]);

        $response = $this->actingAs($user)->put(route('client-reports.schedules.update', $schedule), [
            // An old form can still post weekly; reports are monthly.
            'frequency' => ClientReportSchedule::FREQUENCY_WEEKLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT,
            'recipients' => 'new@example.com',
            'is_enabled' => 0,
        ]);

        $response->assertRedirect(route('client-reports.schedules.index'))
            ->assertSessionHas('status', "Schedule for {$site->domain} updated successfully.");

        $schedule->refresh();
        expect($schedule->frequency)->toBe(ClientReportSchedule::FREQUENCY_MONTHLY)
            ->and($schedule->delivery_mode)->toBe(ClientReportSchedule::MODE_DRAFT)
            ->and($schedule->recipients)->toBe(['new@example.com'])
            ->and($schedule->is_enabled)->toBeFalse();
    });

    it('sends is_enabled=0 when the Enable box is unchecked, so saving a paused schedule keeps it paused', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create(['domain' => 'paused-sched.test']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['client@example.com'],
            'is_enabled' => false,
        ]);

        // A browser omits an unchecked checkbox; the hidden input before it
        // is what reaches the controller.
        $html = $this->actingAs($user)->get(route('client-reports.schedules.edit', $schedule))
            ->assertOk()
            ->getContent();
        expect(preg_match('/<input type="hidden" name="is_enabled" value="0">\s*<input type="checkbox"\s+name="is_enabled"\s+value="1"\s+class/', $html))->toBe(1);

        $this->actingAs($user)->put(route('client-reports.schedules.update', $schedule), [
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => 'client@example.com',
            'is_enabled' => '0',
        ])->assertRedirect(route('client-reports.schedules.index'));

        expect($schedule->refresh()->is_enabled)->toBeFalse();
    });

    it('toggles schedule is_enabled status via toggle endpoint', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create();

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['toggle@example.com'],
            'is_enabled' => true,
        ]);

        $response = $this->actingAs($user)->patch(route('client-reports.schedules.toggle', $schedule));
        $response->assertRedirect(route('client-reports.schedules.index'));

        expect($schedule->fresh()->is_enabled)->toBeFalse();

        $this->actingAs($user)->patch(route('client-reports.schedules.toggle', $schedule));
        expect($schedule->fresh()->is_enabled)->toBeTrue();
    });

    it('deletes a schedule', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create(['domain' => 'delete-sched.test']);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['del@example.com'],
            'is_enabled' => true,
        ]);

        $response = $this->actingAs($user)->delete(route('client-reports.schedules.destroy', $schedule));

        $response->assertRedirect(route('client-reports.schedules.index'))
            ->assertSessionHas('status', "Reporting schedule for {$site->domain} deleted.");

        expect(ClientReportSchedule::where('id', $schedule->id)->exists())->toBeFalse();
    });
});

describe('sendNow immediate execution', function () {
    it('executes immediate send in auto mode by sending mail and advancing next_run_at', function () {
        Mail::fake();

        $user = User::factory()->create();
        $site = reportableSite(['domain' => 'sendnow-auto.test']);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['recipient@sendnow.test'],
            'is_enabled' => true,
            'last_sent_at' => now()->subMonth(), // has sent before: a first report is always held
            'next_run_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($user)
            ->post(route('client-reports.schedules.send-now', $schedule));

        $response->assertRedirect();

        Mail::assertSent(ClientReportMail::class, function ($mail) {
            return $mail->hasTo('recipient@sendnow.test');
        });

        $report = ClientReport::where('site_id', $site->id)->firstOrFail();
        expect($report->status)->toBe('sent')
            ->and($report->sent_at)->not->toBeNull();

        $schedule->refresh();
        expect($schedule->last_sent_at->isToday())->toBeTrue()
            ->and($schedule->next_run_at->isFuture())->toBeTrue();
    });

    it('executes immediate send in draft mode by generating draft report without sending mail', function () {
        Mail::fake();

        $user = User::factory()->create();
        $site = reportableSite(['domain' => 'sendnow-draft.test']);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_WEEKLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT,
            'recipients' => ['draft-reviewer@test.com'],
            'is_enabled' => true,
            'next_run_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($user)
            ->post(route('client-reports.schedules.send-now', $schedule));

        Mail::assertNothingSent();

        $report = ClientReport::where('site_id', $site->id)->firstOrFail();
        expect($report->status)->toBe('generated')
            ->and($report->sent_at)->toBeNull();

        $response->assertRedirect(route('client-reports.show', $report));

        $schedule->refresh();
        expect($schedule->last_sent_at)->toBeNull()
            ->and($schedule->next_run_at->isFuture())->toBeTrue();
    });
});

describe('Console Command: clockwork:send-client-reports', function () {
    it('skips disabled schedules and schedules whose next_run_at is in the future', function () {
        Mail::fake();

        $site1 = reportableSite(['domain' => 'disabled-site.test']);
        $site2 = reportableSite(['domain' => 'future-site.test']);

        // Disabled schedule
        ClientReportSchedule::create([
            'site_id' => $site1->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['client1@test.com'],
            'is_enabled' => false,
            'next_run_at' => now()->subDay(),
        ]);

        // Future schedule
        ClientReportSchedule::create([
            'site_id' => $site2->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['client2@test.com'],
            'is_enabled' => true,
            'next_run_at' => now()->addDays(5),
        ]);

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('skipped (not due until')
            ->assertExitCode(0);

        Mail::assertNothingSent();
        expect(ClientReport::count())->toBe(0);
    });

    it('processes due schedules in auto mode: generates report, emails client, and advances next_run_at', function () {
        Mail::fake();

        $site = reportableSite(['domain' => 'due-site.test']);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_WEEKLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['partner@due-site.test'],
            'is_enabled' => true,
            'last_sent_at' => now()->subMonth(), // has sent before: a first report is always held
            'next_run_at' => now()->subMinutes(10),
        ]);

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('sent report to partner@due-site.test')
            ->expectsOutputToContain('Scheduled client reports dispatch completed (1 processed).')
            ->assertExitCode(0);

        Mail::assertSent(ClientReportMail::class, function ($mail) {
            return $mail->hasTo('partner@due-site.test');
        });

        $report = ClientReport::where('site_id', $site->id)->firstOrFail();
        expect($report->status)->toBe('sent')
            ->and($report->sent_at)->not->toBeNull();

        $schedule->refresh();
        expect($schedule->last_sent_at->isToday())->toBeTrue()
            ->and($schedule->next_run_at->isFuture())->toBeTrue()
            // Created as weekly, run as monthly: next run is the 1st of next month.
            ->and($schedule->next_run_at->toDateString())->toBe(now()->addMonthNoOverflow()->startOfMonth()->toDateString());
    });

    it('processes due schedules in draft mode: generates report without emailing, and advances next_run_at', function () {
        Mail::fake();

        $site = reportableSite(['domain' => 'draft-due-site.test']);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT,
            'recipients' => ['team@draft-due-site.test'],
            'is_enabled' => true,
            'next_run_at' => now()->subHour(),
        ]);

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('compiled, waiting for approval (nothing sent)')
            ->assertExitCode(0);

        Mail::assertNothingSent();

        $report = ClientReport::where('site_id', $site->id)->firstOrFail();
        expect($report->status)->toBe('generated')
            ->and($report->sent_at)->toBeNull();

        $schedule->refresh();
        expect($schedule->last_sent_at)->toBeNull()
            ->and($schedule->next_run_at->isFuture())->toBeTrue();
    });

    it('--force bypasses the due-date check and processes future schedules', function () {
        Mail::fake();

        $site = reportableSite(['domain' => 'forced-site.test']);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['forced@site.test'],
            'is_enabled' => true,
            'last_sent_at' => now()->subMonth(), // has sent before: a first report is always held
            'next_run_at' => now()->addDays(20), // not due!
        ]);

        // Without force: skipped
        $this->artisan('clockwork:send-client-reports --site='.$site->id)
            ->expectsOutputToContain('skipped (not due until')
            ->assertExitCode(0);

        Mail::assertNothingSent();

        // With force: processed!
        $this->artisan('clockwork:send-client-reports --site='.$site->id.' --force')
            ->expectsOutputToContain('sent report to forced@site.test')
            ->assertExitCode(0);

        Mail::assertSent(ClientReportMail::class);
        expect(ClientReport::where('site_id', $site->id)->exists())->toBeTrue();
    });

    it('forcing a not-yet-due schedule does not skip its originally planned cycle', function () {
        // Regression: advanceNextRun() used to chain from the schedule's own
        // (still-future) next_run_at when forced/run early, silently
        // skipping the originally planned dispatch — e.g. a monthly schedule
        // due 2026-10-01, force-run on 2026-09-15, would jump straight to
        // 2026-11-01 and the client would never get an October report.
        Mail::fake();

        $site = reportableSite(['domain' => 'early-force-site.test']);
        $originalNextRun = now()->addDays(20);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['forced@site.test'],
            'is_enabled' => true,
            'next_run_at' => $originalNextRun,
        ]);

        $this->artisan('clockwork:send-client-reports --site='.$site->id.' --force')
            ->assertExitCode(0);

        $schedule->refresh();
        // Should land ~1 month from now (today + interval), not ~2 months
        // from now (the original future next_run_at + interval).
        expect($schedule->next_run_at->lessThan($originalNextRun->copy()->addMonth()->subDays(15)))->toBeTrue();
    });

    it('applies custom template sections when schedule references a template', function () {
        Mail::fake();

        $site = reportableSite(['domain' => 'custom-tpl-site.test']);

        $template = ClientReportTemplate::create([
            'name' => 'Backups & Traffic Only',
            'sections' => ['backups', 'traffic'],
            'is_default' => false,
        ]);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'template_id' => $template->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT,
            'recipients' => [],
            'is_enabled' => true,
            'next_run_at' => now()->subDay(),
        ]);

        $this->artisan('clockwork:send-client-reports --site='.$site->id)
            ->assertExitCode(0);

        $report = ClientReport::where('site_id', $site->id)->firstOrFail();
        expect($report->template_id)->toBe($template->id)
            ->and($report->sections_data)->toHaveKey('backups')
            ->and($report->sections_data)->toHaveKey('traffic')
            ->and($report->sections_data)->not->toHaveKey('uptime')
            ->and($report->sections_data)->not->toHaveKey('security');
    });

    it('verifies that the command is registered on the scheduler', function () {
        $schedule = app(Schedule::class);

        $scheduledCommands = collect($schedule->events())
            ->filter(fn (Event $event) => str_contains($event->command ?? '', 'clockwork:send-client-reports'));

        expect($scheduledCommands->isNotEmpty())->toBeTrue();

        /** @var Event $event */
        $event = $scheduledCommands->first();
        expect($event->expression)->toBe('0 6 * * *'); // daily at 06:00
    });
});

describe('ClientReportSchedule next-run cadence', function () {
    it('snaps monthly runs to the 1st at midnight so the 06:00 tick never slips a day', function () {
        $schedule = new ClientReportSchedule(['frequency' => ClientReportSchedule::FREQUENCY_MONTHLY]);

        // A batch that finishes a few minutes after the 06:00 tick on Nov 1.
        $next = $schedule->computeNextRun(Carbon::parse('2026-11-01 06:04:37', 'UTC'));

        expect($next->toDateTimeString())->toBe('2026-12-01 00:00:00');
    });

    it('does not overflow past short months', function () {
        $schedule = new ClientReportSchedule(['frequency' => ClientReportSchedule::FREQUENCY_MONTHLY]);

        expect($schedule->computeNextRun(Carbon::parse('2027-01-31 06:01:00', 'UTC'))->toDateTimeString())
            ->toBe('2027-02-01 00:00:00');
    });

    it('runs a schedule set to weekly as monthly, since every run reports on the previous month', function () {
        $schedule = new ClientReportSchedule(['frequency' => ClientReportSchedule::FREQUENCY_WEEKLY]);

        expect($schedule->frequency)->toBe(ClientReportSchedule::FREQUENCY_MONTHLY)
            ->and($schedule->computeNextRun(Carbon::parse('2026-11-02 06:03:00', 'UTC'))->toDateTimeString())
            ->toBe('2026-12-01 00:00:00');
    });

    it('is due again at the next month\'s 06:00 tick after a slow send', function () {
        $this->travelTo(Carbon::parse('2026-11-01 06:04:37', 'UTC'));
        $schedule = ClientReportSchedule::create([
            'site_id' => reportableSite()->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT,
            'recipients' => [],
            'is_enabled' => true,
        ]);
        $schedule->advanceNextRun();

        $this->travelTo(Carbon::parse('2026-12-01 06:00:00', 'UTC'));

        expect($schedule->fresh()->isDue())->toBeTrue();
    });
});

describe('partial delivery failures', function () {
    /**
     * Swap the mailer for one that throws for any address currently in
     * $failing (mutable, so a test can let a retry succeed) and records every
     * address it actually delivered to.
     */
    function mailerFailingFor(ArrayObject $failing): ArrayObject
    {
        $delivered = new ArrayObject;

        Mail::shouldReceive('to')->andReturnUsing(function (string $email) use ($failing, $delivered) {
            $pending = Mockery::mock();
            $pending->shouldReceive('send')->andReturnUsing(function () use ($email, $failing, $delivered) {
                if (in_array($email, $failing->getArrayCopy(), true)) {
                    throw new RuntimeException("550 mailbox unavailable: {$email}");
                }
                $delivered[] = $email;
            });

            return $pending;
        });

        return $delivered;
    }

    function dueAutoSchedule(array $recipients): ClientReportSchedule
    {
        return ClientReportSchedule::create([
            'site_id' => reportableSite()->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => $recipients,
            'is_enabled' => true,
            'last_sent_at' => now()->subMonth(), // has sent before: a first report is always held
            'next_run_at' => now()->subHour(),
        ]);
    }

    it('records who got the report and leaves the schedule due when one recipient fails', function () {
        $delivered = mailerFailingFor(new ArrayObject(['bad@client.test']));
        $schedule = dueAutoSchedule(['a@client.test', 'bad@client.test', 'c@client.test']);

        // Red in Scheduled Jobs, so a mail outage doesn't look like a clean run.
        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('failed for bad@client.test')
            ->expectsOutputToContain("1 site(s) have recipients who didn't get the report")
            ->assertFailed();

        expect($delivered->getArrayCopy())->toBe(['a@client.test', 'c@client.test']);

        $report = ClientReport::sole();
        expect($report->status)->toBe('generated')
            ->and($report->sent_to)->toBe(['a@client.test', 'c@client.test'])
            ->and($report->schedule_id)->toBe($schedule->id);

        // Not stamped by this run: it still shows last month's send.
        $schedule->refresh();
        expect($schedule->last_sent_at->lessThan(now()->subDay()))->toBeTrue()
            ->and($schedule->isDue())->toBeTrue();
    });

    it('resumes the same report on the next run and only emails the recipient that failed', function () {
        $failing = new ArrayObject(['bad@client.test']);
        $delivered = mailerFailingFor($failing);
        $schedule = dueAutoSchedule(['a@client.test', 'bad@client.test', 'c@client.test']);
        $this->artisan('clockwork:send-client-reports')->assertFailed();

        $failing->exchangeArray([]);
        $delivered->exchangeArray([]);

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('sent report to bad@client.test (resumed earlier partial send)')
            ->assertExitCode(0);

        expect($delivered->getArrayCopy())->toBe(['bad@client.test']);

        $report = ClientReport::sole();
        expect($report->status)->toBe('sent')
            ->and($report->sent_to)->toBe(['a@client.test', 'c@client.test', 'bad@client.test']);

        $schedule->refresh();
        expect($schedule->last_sent_at->isToday())->toBeTrue()
            ->and($schedule->next_run_at->isFuture())->toBeTrue();
    });

    it('does not pile up duplicate reports while every send keeps failing', function () {
        mailerFailingFor(new ArrayObject(['only@client.test']));
        dueAutoSchedule(['only@client.test']);

        $this->artisan('clockwork:send-client-reports')->assertFailed();
        $this->artisan('clockwork:send-client-reports')->assertFailed();

        expect(ClientReport::count())->toBe(1)
            ->and(ClientReport::sole()->sent_to)->toBeNull();
    });

    it('Send now reports the failed addresses and only retries those', function () {
        $user = User::factory()->create();
        mailerFailingFor(new ArrayObject(['bad@client.test']));
        $schedule = dueAutoSchedule(['a@client.test', 'bad@client.test']);

        $this->actingAs($user)
            ->post(route('client-reports.schedules.send-now', $schedule))
            ->assertSessionHas('status_error', fn (string $msg) => str_contains($msg, 'bad@client.test')
                && str_contains($msg, 'Delivered to a@client.test'));

        expect(ClientReport::sole()->sent_to)->toBe(['a@client.test']);
    });
});

describe('care-plan customers only', function () {
    it('skips a schedule whose site has no care plan, and moves it on to next month', function () {
        Mail::fake();
        $site = Site::factory()->create(['domain' => 'no-plan.test', 'care_plan_enabled' => false, 'hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM]);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO, 'recipients' => ['client@no-plan.test'],
            'is_enabled' => true, 'next_run_at' => now()->subHour(),
        ]);

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('no-plan.test: skipped this month (care plan is off')
            ->assertSuccessful();

        Mail::assertNothingSent();
        expect(ClientReport::count())->toBe(0)
            ->and($schedule->fresh()->next_run_at->isFuture())->toBeTrue();
    });

    it('records the sites a run skipped for having no care plan, once per run', function () {
        Mail::fake();
        foreach (['first-no-plan.example.com', 'second-no-plan.example.com'] as $domain) {
            $site = Site::factory()->create(['domain' => $domain, 'care_plan_enabled' => false, 'hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM]);
            ClientReportSchedule::create([
                'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
                'delivery_mode' => ClientReportSchedule::MODE_AUTO, 'recipients' => ['client@example.com'],
                'is_enabled' => true, 'next_run_at' => now()->subHour(),
            ]);
        }

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('first-no-plan.example.com: skipped this month (care plan is off')
            ->assertSuccessful();

        $log = ActionLog::where('action_type', SendScheduledClientReports::ACTION_SKIPPED)->sole();
        expect($log->site_id)->toBeNull()
            ->and($log->details)->toBe(['domains' => ['first-no-plan.example.com', 'second-no-plan.example.com'], 'reason' => 'no_care_plan'])
            ->and($log->summary)->toBe('Skipped 2 scheduled client reports (no care plan): first-no-plan.example.com, second-no-plan.example.com')
            ->and($log->actor)->toBe('scheduled');

        // Nothing due, nothing skipped: no entry.
        $this->artisan('clockwork:send-client-reports')->assertSuccessful();
        expect(ActionLog::where('action_type', SendScheduledClientReports::ACTION_SKIPPED)->count())->toBe(1);
    });

    it('refuses Send now for a site with no care plan', function () {
        $user = User::factory()->create();
        $site = Site::factory()->create(['care_plan_enabled' => false]);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT, 'recipients' => [], 'is_enabled' => true,
        ]);

        $this->actingAs($user)->post(route('client-reports.schedules.send-now', $schedule))
            ->assertSessionHas('status_error', fn ($m) => str_contains($m, 'no care plan'));
        expect(ClientReport::count())->toBe(0);
    });
});

describe('hold for review', function () {
    it('keeps an auto report as a draft when something needs a person, and moves the schedule on', function () {
        Mail::fake();
        // A SpinupWP site whose backups were never checked: "Backups could not be checked."
        $site = Site::factory()->carePlan()->create(['domain' => 'flagged.test', 'hosting_provider' => Site::HOSTING_PROVIDER_SPINUPWP, 'uptime_last_checked_at' => now()]);
        checkedCoreFiles($site);
        cleanSecurityScans($site);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO, 'recipients' => ['client@flagged.test'],
            'is_enabled' => true, 'next_run_at' => now()->subHour(), 'last_sent_at' => now()->subMonth(),
        ]);

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('flagged.test: held as a draft for review: Backups could not be checked.')
            ->assertSuccessful();

        Mail::assertNothingSent();
        $report = ClientReport::sole();
        expect($report->status)->toBe('generated')
            ->and($report->sections_data['meta']['review_reasons'])->toBe(['Backups could not be checked.'])
            ->and($schedule->fresh()->next_run_at->isFuture())->toBeTrue();

        // Running again in the same period never sends a held report by itself,
        // and leaves one live copy: the older one is superseded.
        $this->artisan('clockwork:send-client-reports', ['--force' => true])->assertSuccessful();
        $this->artisan('clockwork:send-client-reports', ['--force' => true])->assertSuccessful();
        Mail::assertNothingSent();
        expect(ClientReport::where('status', ClientReport::STATUS_GENERATED)->count())->toBe(1)
            ->and(ClientReport::where('status', ClientReport::STATUS_SUPERSEDED)->count())->toBe(2);
    });

    it('checks a draft-mode report too, and never emails it unchecked after switching to auto', function () {
        Mail::fake();
        $site = Site::factory()->carePlan()->create(['domain' => 'was-draft.test', 'hosting_provider' => Site::HOSTING_PROVIDER_SPINUPWP, 'uptime_last_checked_at' => now()]);
        checkedCoreFiles($site);
        cleanSecurityScans($site);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT, 'recipients' => ['client@was-draft.test'],
            'is_enabled' => true, 'next_run_at' => now()->subHour(),
        ]);

        $this->artisan('clockwork:send-client-reports')->assertSuccessful();
        expect(ClientReport::sole()->sections_data['meta']['review_reasons'])->toBe(['Backups could not be checked.']);

        $schedule->update(['delivery_mode' => ClientReportSchedule::MODE_AUTO]);
        $this->artisan('clockwork:send-client-reports', ['--force' => true])->assertSuccessful();

        Mail::assertNothingSent();
    });

    it('will not send a superseded copy by hand', function () {
        Mail::fake();
        $user = User::factory()->create();
        $report = ClientReport::create([
            'site_id' => reportableSite()->id, 'title' => 'Old copy', 'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(), 'sections_data' => ['meta' => []],
            'client_email' => 'client@example.com', 'status' => ClientReport::STATUS_SUPERSEDED,
        ]);

        $this->actingAs($user)->post(route('client-reports.send', $report))->assertSessionHas('status_error');
        Mail::assertNothingSent();
    });

    it('shows the review reasons to operators but never on the public view', function () {
        $this->mockIssueCounterZero();
        $user = User::factory()->create();
        $site = reportableSite();
        $data = app(ClientReportCompiler::class)->compile($site, now()->subMonth()->startOfMonth(), now()->subMonth()->endOfMonth());
        $data['meta']['review_reasons'] = ['Backups could not be checked.'];
        $report = ClientReport::create([
            'site_id' => $site->id, 'title' => 'Held', 'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(), 'status' => ClientReport::STATUS_GENERATED, 'sections_data' => $data,
        ]);

        $this->actingAs($user)->get(route('client-reports.show', $report))->assertSee('Backups could not be checked.');
        $this->get(route('client-reports.public', $report->public_token))->assertDontSee('Backups could not be checked.');
    });

    it('sends a clean auto report straight away', function () {
        Mail::fake();
        $site = reportableSite(['domain' => 'clean.test']);
        ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO, 'recipients' => ['client@clean.test'],
            'is_enabled' => true, 'next_run_at' => now()->subHour(), 'last_sent_at' => now()->subMonth(),
        ]);

        $this->artisan('clockwork:send-client-reports')->assertSuccessful();

        Mail::assertSent(ClientReportMail::class, 1);
        expect(ClientReport::sole()->status)->toBe('sent');
    });

    it('recompiles an unsent copy compiled under older report rules instead of emailing it as it is', function () {
        Mail::fake();
        $site = reportableSite(['domain' => 'outdated.test']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO, 'recipients' => ['client@outdated.test'],
            'is_enabled' => true, 'next_run_at' => now()->subHour(), 'last_sent_at' => now()->subMonths(2),
        ]);
        // Last month's copy from before the latest rules: not held, nobody has it.
        $data = app(ClientReportCompiler::class)->compile($site, now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth());
        $data['meta']['schema_version'] = 3;
        $old = ClientReport::create([
            'site_id' => $site->id, 'schedule_id' => $schedule->id, 'title' => 'Old copy',
            'period_start' => now()->subMonthNoOverflow()->startOfMonth(), 'period_end' => now()->subMonthNoOverflow()->endOfMonth(),
            'sections_data' => $data, 'status' => ClientReport::STATUS_GENERATED,
        ]);

        $this->artisan('clockwork:send-client-reports')->assertSuccessful();

        $sent = ClientReport::query()->where('status', 'sent')->sole();
        expect($old->fresh()->status)->toBe(ClientReport::STATUS_SUPERSEDED)
            ->and($sent->id)->not->toBe($old->id)
            ->and($sent->sections_data['meta']['schema_version'])->toBe(ClientReportCompiler::SCHEMA_VERSION);
        Mail::assertSent(ClientReportMail::class, fn ($mail) => $mail->report->is($sent));
    });

    it('holds a schedule\'s first report, and sends the next clean one by itself once that was sent by hand', function () {
        Mail::fake();
        $user = User::factory()->create();
        $site = reportableSite(['domain' => 'first.test']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO, 'recipients' => ['client@first.test'],
            'is_enabled' => true, 'next_run_at' => now()->subHour(),
        ]);

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('first.test: held as a draft for review: This is the first report from this schedule.')
            ->assertSuccessful();

        Mail::assertNothingSent();
        $first = ClientReport::sole();
        expect($first->sections_data['meta']['review_reasons'])->toBe([ScheduledReportRunner::FIRST_REPORT_REASON])
            ->and($schedule->fresh()->next_run_at->isFuture())->toBeTrue();

        $this->actingAs($user)->post(route('client-reports.send', $first))->assertSessionHas('status');
        Mail::assertSent(ClientReportMail::class, 1);
        expect($schedule->fresh()->last_sent_at)->not->toBeNull();

        // Next month: clean, so it goes out by itself.
        $this->travel(1)->months();
        $site->update(['uptime_last_checked_at' => now()]); // the probe kept running
        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('first.test: sent report to client@first.test')
            ->assertSuccessful();
        Mail::assertSent(ClientReportMail::class, 2);
    });

    it('does not hold a draft-mode report just for being the first', function () {
        Mail::fake();
        $site = reportableSite(['domain' => 'first-draft.test']);
        ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT, 'recipients' => ['client@first-draft.test'],
            'is_enabled' => true, 'next_run_at' => now()->subHour(),
        ]);

        $this->artisan('clockwork:send-client-reports')->assertSuccessful();

        expect(ClientReport::sole()->sections_data['meta'])->not->toHaveKey('review_reasons');
    });
});

describe('a period that was already sent', function () {
    it('does not email anyone again when a failed run was finished by hand', function () {
        $user = User::factory()->create();
        $failing = new ArrayObject(['bad@client.test']);
        $delivered = mailerFailingFor($failing);
        $schedule = dueAutoSchedule(['a@client.test', 'bad@client.test']);
        $this->artisan('clockwork:send-client-reports')->assertFailed();

        // Mail works again; someone finishes it from the history table.
        $failing->exchangeArray([]);
        $this->actingAs($user)->post(route('client-reports.send', ClientReport::sole()))->assertSessionHas('status');
        expect($delivered->getArrayCopy())->toBe(['a@client.test', 'bad@client.test']);

        // The schedule was still due; the next morning's run must not send it again.
        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('every recipient already had this report; nothing sent')
            ->assertExitCode(0);

        expect($delivered->getArrayCopy())->toBe(['a@client.test', 'bad@client.test'])
            ->and(ClientReport::count())->toBe(1)
            ->and($schedule->fresh()->next_run_at->isFuture())->toBeTrue();
    });

    it('does not re-send a period already sent when Send now is pressed again', function () {
        Mail::fake();
        $user = User::factory()->create();
        $schedule = dueAutoSchedule(['client@example.test']);

        $this->actingAs($user)->post(route('client-reports.schedules.send-now', $schedule));
        $this->actingAs($user)->post(route('client-reports.schedules.send-now', $schedule))
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'nothing was sent'));

        Mail::assertSent(ClientReportMail::class, 1);
        expect(ClientReport::count())->toBe(1);
    });
});

describe('report period', function () {
    it('reports last month even on the 31st, when subtracting a month overflows', function () {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00'));
        $schedule = dueAutoSchedule(['client@example.test']);

        $this->artisan('clockwork:send-client-reports', ['--force' => true])->assertExitCode(0);

        $report = ClientReport::sole();
        expect($report->period_start->toDateString())->toBe('2026-11-01')
            ->and($report->period_end->toDateString())->toBe('2026-11-30');
    });
});

describe('a site whose report crashes', function () {
    it('keeps going with the other sites, and exits as failed so Scheduled Jobs shows it', function () {
        Mail::fake();
        $broken = dueAutoSchedule(['a@broken.test']);
        $fine = dueAutoSchedule(['a@fine.test']);
        $this->mock(ClientReportCompiler::class, function ($mock) use ($broken) {
            $mock->shouldReceive('compile')->andReturnUsing(function (Site $site) use ($broken) {
                if ($site->id === $broken->site_id) {
                    throw new RuntimeException('compile exploded');
                }

                return ['meta' => ['schema_version' => ClientReportCompiler::SCHEMA_VERSION], 'branding' => [], 'site' => ['domain' => $site->domain]];
            });
        });

        $this->artisan('clockwork:send-client-reports')
            ->expectsOutputToContain('compile exploded')
            ->expectsOutputToContain('1 site(s) failed')
            ->assertFailed();

        Mail::assertSent(ClientReportMail::class, 1);
        expect($broken->fresh()->isDue())->toBeTrue()
            ->and($fine->fresh()->isDue())->toBeFalse();
    });
});

describe('sending a partly sent report by hand', function () {
    it('only emails the recipients who do not have it yet', function () {
        Mail::fake();
        $user = User::factory()->create();
        $report = ClientReport::create([
            'site_id' => reportableSite()->id, 'title' => 'Partly sent', 'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(), 'sections_data' => ['meta' => []],
            'client_email' => 'a@client.test, b@client.test', 'sent_to' => ['a@client.test'],
            'status' => ClientReport::STATUS_GENERATED,
        ]);

        $this->actingAs($user)->post(route('client-reports.send', $report))
            ->assertSessionHas('status', 'Report emailed to b@client.test.');

        Mail::assertSent(ClientReportMail::class, 1);
        Mail::assertSent(ClientReportMail::class, fn ($mail) => $mail->hasTo('b@client.test'));
        expect($report->fresh()->status)->toBe(ClientReport::STATUS_SENT)
            ->and($report->fresh()->sent_to)->toBe(['a@client.test', 'b@client.test']);
    });

    it('sends a fully sent report to everyone again when asked', function () {
        Mail::fake();
        $user = User::factory()->create();
        $report = ClientReport::create([
            'site_id' => reportableSite()->id, 'title' => 'Sent', 'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(), 'sections_data' => ['meta' => []],
            'client_email' => 'a@client.test, b@client.test', 'sent_to' => ['a@client.test', 'b@client.test'],
            'status' => ClientReport::STATUS_SENT,
        ]);

        $this->actingAs($user)->post(route('client-reports.send', $report))->assertSessionHas('status');

        Mail::assertSent(ClientReportMail::class, 2);
    });
});

describe('bidirectional WordPress report recipient sync', function () {
    it('keeps a client\'s WordPress edit when a report run happens before the next sync', function () {
        // Regression: "which side is newer" compared the WordPress edit time
        // with schedule.updated_at, and a report run bumps updated_at
        // (advanceNextRun, last_sent_at). A client who removed a recipient
        // the day before the monthly run had the old list pushed back.
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
        $site = reportableSite(['domain' => 'run-between.test']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['stays@run-between.test', 'removed@run-between.test'],
            'is_enabled' => true,
        ]);

        // Nov 30: the client removes a recipient in wp-admin.
        $this->travelTo(Carbon::parse('2026-11-30 15:00:00', 'UTC'));
        $wpEditedAt = now()->toIso8601String();

        // Dec 1 06:00: the monthly run advances the schedule and records a send.
        $this->travelTo(Carbon::parse('2026-12-01 06:00:00', 'UTC'));
        $schedule->advanceNextRun();
        $schedule->update(['last_sent_at' => now()]);
        expect($schedule->fresh()->updated_at->toIso8601String())->toBe(now()->toIso8601String());

        // Dec 1 06:30: the nightly snapshot reconciles.
        $this->travelTo(Carbon::parse('2026-12-01 06:30:00', 'UTC'));
        Http::fake();
        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
            'client_notifications' => [
                'report_recipients' => ['stays@run-between.test'],
                'report_frequency' => 'monthly',
                'report_enabled' => true,
                'report_recipients_updated_at' => $wpEditedAt,
                'report_recipients_updated_by' => 'wp_admin',
            ],
        ]);

        expect($schedule->fresh()->recipients)->toBe(['stays@run-between.test']);
        Http::assertNothingSent(); // Control did not push the old list back
    });

    it('only moves recipients_changed_at when recipients, frequency or enabled state change', function () {
        $this->travelTo(Carbon::parse('2026-11-01 00:00:00', 'UTC'));
        $schedule = ClientReportSchedule::create([
            'site_id' => reportableSite(['domain' => 'stamp.test'])->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['a@stamp.test'],
            'is_enabled' => true,
        ]);
        $created = $schedule->recipients_changed_at->toIso8601String();
        expect($created)->toBe(now()->toIso8601String());

        $this->travel(1)->days();
        $schedule->advanceNextRun();
        $schedule->update(['last_sent_at' => now(), 'delivery_mode' => ClientReportSchedule::MODE_DRAFT]);
        expect($schedule->fresh()->recipients_changed_at->toIso8601String())->toBe($created);

        $this->travel(1)->days();
        $schedule->update(['recipients' => ['a@stamp.test', 'b@stamp.test']]);
        $afterRecipients = $schedule->fresh()->recipients_changed_at->toIso8601String();
        expect($afterRecipients)->toBe(now()->toIso8601String());

        $this->travel(1)->days();
        $schedule->update(['is_enabled' => false]);
        expect($schedule->fresh()->recipients_changed_at->toIso8601String())->toBe(now()->toIso8601String());
    });

    it('does not let a WordPress timestamp from the future override Control', function () {
        $site = reportableSite(['domain' => 'fast-clock.test']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['control@fast-clock.test'],
            'is_enabled' => true,
        ]);
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
            'client_notifications' => [
                'report_recipients' => ['injected@elsewhere.test'],
                'report_frequency' => 'monthly',
                'report_enabled' => true,
                'report_recipients_updated_at' => now()->addYears(5)->toIso8601String(),
                'report_recipients_updated_by' => 'wp_admin',
            ],
        ]);

        expect($schedule->fresh()->recipients)->toBe(['control@fast-clock.test']);
    });

    it('updates an existing ClientReportSchedule when WP admin saves newer recipients in Companion/Renegade', function () {
        $site = reportableSite(['domain' => 'wp-sync.test']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['old@wp-sync.test'],
            'is_enabled' => true,
        ]);

        // Travel forward 10 seconds so WP admin edit is newer than schedule.updated_at
        $this->travel(10)->seconds();

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
            'client_notifications' => [
                'slack_webhook_url' => '',
                'report_recipients' => ['new1@wp-sync.test', 'NEW2@wp-sync.test', 'not-an-email'],
                'report_frequency' => 'weekly',
                'report_enabled' => true,
                'report_recipients_updated_at' => now()->toIso8601String(),
                'report_recipients_updated_by' => 'wp_admin',
            ],
        ]);

        $schedule->refresh();
        expect($schedule->recipients)->toBe(['new1@wp-sync.test', 'new2@wp-sync.test'])
            // Reports are monthly; WordPress's "weekly" is taken as monthly.
            ->and($schedule->frequency)->toBe('monthly')
            ->and($schedule->is_enabled)->toBeTrue();
    });

    it('creates a new ClientReportSchedule when a care-plan site adds recipients in WP Admin', function () {
        $site = reportableSite(['domain' => 'new-wp-schedule.test']);

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
            'client_notifications' => [
                'slack_webhook_url' => '',
                'report_recipients' => ['owner@new-wp-schedule.test'],
                'report_frequency' => 'monthly',
                'report_enabled' => true,
                'report_recipients_updated_at' => now()->toIso8601String(),
                'report_recipients_updated_by' => 'wp_admin',
            ],
        ]);

        $schedule = ClientReportSchedule::where('site_id', $site->id)->first();
        expect($schedule)->not->toBeNull()
            ->and($schedule->recipients)->toBe(['owner@new-wp-schedule.test'])
            ->and($schedule->frequency)->toBe('monthly')
            ->and($schedule->is_enabled)->toBeTrue();
    });

    it('ignores older WP admin edits when Control schedule was updated more recently', function () {
        $site = reportableSite(['domain' => 'control-wins.test']);
        $wpEditTime = now()->subMinutes(10);

        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['control-latest@control-wins.test'],
            'is_enabled' => true,
        ]);

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
            'client_notifications' => [
                'slack_webhook_url' => '',
                'report_recipients' => ['stale-wp@control-wins.test'],
                'report_frequency' => 'weekly',
                'report_enabled' => false,
                'report_recipients_updated_at' => $wpEditTime->toIso8601String(),
                'report_recipients_updated_by' => 'wp_admin',
            ],
        ]);

        $schedule->refresh();
        expect($schedule->recipients)->toBe(['control-latest@control-wins.test'])
            ->and($schedule->frequency)->toBe('monthly')
            ->and($schedule->is_enabled)->toBeTrue();
    });
    it('caps recipients, keeps reports monthly, and will not enable without an active care plan', function () {
        $site = reportableSite(['domain' => 'clamp.test']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id,
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['old@clamp.test'],
            'is_enabled' => false,
            'next_run_at' => now()->addYear(),
        ]);

        $this->travel(10)->seconds();

        $many = array_map(fn ($i) => "u{$i}@clamp.test", range(1, 30));

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
            'client_notifications' => [
                'report_recipients' => $many,
                'report_frequency' => 'weekly',
                'report_enabled' => true,
                'report_recipients_updated_at' => now()->toIso8601String(),
                'report_recipients_updated_by' => 'wp_admin',
            ],
        ]);

        $schedule->refresh();
        expect($schedule->recipients)->toHaveCount(ReportRecipientsSyncService::MAX_WP_RECIPIENTS)
            ->and($schedule->frequency)->toBe('monthly');
    });

    it('does not tell WordPress reports are active for a site with no Control schedule', function () {
        $client = Client::create(['name' => 'Jane Example', 'email' => 'jane@no-schedule.example.com']);
        $site = reportableSite(['domain' => 'no-schedule.example.com', 'client_id' => $client->id]);

        $payload = app(ReportRecipientsSyncService::class)->resolvePayloadForSite($site);

        // The client's addresses are still offered, but nothing will send.
        expect($payload)->toMatchArray(['report_enabled' => false, 'report_recipients' => ['jane@no-schedule.example.com']]);
    });

    it('reports active only while the site\'s schedule is enabled', function () {
        $site = reportableSite(['domain' => 'scheduled.example.com']);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['owner@scheduled.example.com'], 'is_enabled' => true,
        ]);
        $service = app(ReportRecipientsSyncService::class);

        expect($service->resolvePayloadForSite($site)['report_enabled'])->toBeTrue();

        $schedule->update(['is_enabled' => false]);

        expect($service->resolvePayloadForSite($site->fresh())['report_enabled'])->toBeFalse();
    });

    it('seeds a WordPress that has never had recipients with "not active" when Control has no schedule', function () {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $client = Client::create(['name' => 'Jane Example', 'email' => 'jane@unseeded.example.com']);
        $site = Site::factory()->carePlan()->withCompanionInstalled()->create([
            'domain' => 'unseeded.example.com', 'hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM, 'client_id' => $client->id,
        ]);

        app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
            'client_notifications' => ['report_recipients' => [], 'report_frequency' => 'monthly', 'report_enabled' => false],
        ]);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/client-notifications') && $request['report_enabled'] === false);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/client-notifications') && $request['report_enabled'] === true);
        expect(ClientReportSchedule::where('site_id', $site->id)->exists())->toBeFalse();
    });

    it('corrects a WordPress that an earlier push left showing reports as active with no Control schedule', function () {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $site = Site::factory()->carePlan()->withCompanionInstalled()->create([
            'domain' => 'seeded-active.example.com', 'hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM,
        ]);
        $service = app(ReportRecipientsSyncService::class);
        $seeded = ['report_recipients' => ['owner@seeded-active.example.com'], 'report_frequency' => 'monthly',
            'report_recipients_updated_at' => now()->subMonth()->toIso8601String(), 'report_recipients_updated_by' => 'control'];

        $service->reconcileFromSnapshot($site, ['client_notifications' => $seeded + ['report_enabled' => true]]);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/client-notifications') && $request['report_enabled'] === false);

        // Once WordPress says "not active", nothing more is pushed.
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $service->reconcileFromSnapshot($site->fresh(), ['client_notifications' => $seeded + ['report_enabled' => false]]);

        Http::assertNothingSent();
    });

    it('pushes a disabled payload when a schedule is removed', function () {
        $site = reportableSite(['domain' => 'removed.test']);

        $service = app(ReportRecipientsSyncService::class);
        $payload = $service->resolvePayloadForSite($site, null);
        expect($payload)->toHaveKey('report_enabled');
        // pushToSite short-circuits without Companion; the removal flag is exercised via the controller path.
        expect($service->pushToSite($site, null, scheduleRemoved: true))->toBeFalse();
    });
});

describe('sending safely around the monthly run', function () {
    it('applies edited schedule recipients to its unsent reports, not to sent ones', function () {
        $user = User::factory()->create();
        $site = reportableSite();
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_AUTO, 'recipients' => ['old@client.test', 'wrong@client.test'], 'is_enabled' => true,
        ]);
        $report = fn (string $status, array $sentTo = []) => ClientReport::create([
            'site_id' => $site->id, 'schedule_id' => $schedule->id, 'title' => 'Report', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'sections_data' => [], 'client_email' => 'old@client.test, wrong@client.test', 'status' => $status, 'sent_to' => $sentTo,
        ]);
        $held = $report(ClientReport::STATUS_GENERATED);
        $sent = $report(ClientReport::STATUS_SENT, ['old@client.test', 'wrong@client.test']);

        $this->actingAs($user)->put(route('client-reports.schedules.update', $schedule), [
            'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => "old@client.test\nnew@client.test", 'is_enabled' => '1',
        ])->assertRedirect();

        expect($held->refresh()->recipients())->toBe(['old@client.test', 'new@client.test'])
            ->and($held->recipientsToSend())->toBe(['old@client.test', 'new@client.test'])
            ->and($sent->refresh()->client_email)->toBe('old@client.test, wrong@client.test');
    });

    it('treats addresses that differ only in case as one recipient', function () {
        expect(ClientReport::parseRecipients('Jane@Client.test, jane@client.test; bob@client.test'))->toBe(['Jane@Client.test', 'bob@client.test']);

        $report = new ClientReport(['client_email' => 'Jane@Client.test, bob@client.test', 'status' => ClientReport::STATUS_GENERATED]);
        $report->sent_to = ['jane@client.test'];
        expect($report->recipientsToSend())->toBe(['bob@client.test']);
    });

    it('does not email someone a second send already reached while it waited', function () {
        Mail::fake();
        $site = reportableSite();
        $report = ClientReport::create([
            'site_id' => $site->id, 'title' => 'Report', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'sections_data' => ['meta' => ['schema_version' => ClientReportCompiler::SCHEMA_VERSION]], 'client_email' => 'a@client.test, b@client.test', 'status' => ClientReport::STATUS_GENERATED,
        ]);
        // A double click: both requests loaded the report before either sent.
        $second = ClientReport::find($report->id);
        app(ClientReportSender::class)->send($report, ['a@client.test', 'b@client.test']);

        $failed = app(ClientReportSender::class)->send($second, ['a@client.test', 'b@client.test']);

        expect($failed)->toBe([]);
        Mail::assertSent(ClientReportMail::class, 2);
    });

    it('does not compile a second live report when a draft schedule is run after its report was sent', function () {
        Mail::fake();
        $schedule = ClientReportSchedule::create([
            'site_id' => reportableSite()->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY,
            'delivery_mode' => ClientReportSchedule::MODE_DRAFT, 'recipients' => ['client@client.test'], 'is_enabled' => true,
            'next_run_at' => now()->subHour(),
        ]);
        $month = now()->subMonthNoOverflow();
        $sent = ClientReport::create([
            'site_id' => $schedule->site_id, 'schedule_id' => $schedule->id, 'title' => 'Report',
            'period_start' => $month->copy()->startOfMonth(), 'period_end' => $month->copy()->endOfMonth()->startOfDay(),
            'sections_data' => [], 'client_email' => 'client@client.test', 'status' => ClientReport::STATUS_SENT, 'sent_to' => ['client@client.test'],
        ]);

        $run = app(ScheduledReportRunner::class)->run($schedule);

        expect($run->report->is($sent))->toBeTrue()
            ->and(ClientReport::count())->toBe(1);
        Mail::assertNothingSent();
    });

    it('warns before sending a report that was already sent', function () {
        $report = new ClientReport(['client_email' => 'client@client.test', 'status' => ClientReport::STATUS_SENT]);
        $report->sent_at = Carbon::parse('2026-12-01 06:00');

        expect(ReportState::sendConfirmation($report))
            ->toStartWith('This report was already sent on Dec 1, 2026. Sending it again emails everyone on it a second copy.');
    });
});

describe('a care plan that ended as the month did', function () {
    it('still compiles the month, held, when the care plan was switched off after it ended', function () {
        Mail::fake();
        $this->travelTo(Carbon::parse('2026-12-01 06:00:00'));
        $site = reportableSite(['domain' => 'lapsed.test', 'care_plan_enabled' => false]);
        ActionLog::create(['site_id' => $site->id, 'action_type' => ActionLog::TYPE_CARE_PLAN_TOGGLED, 'target' => 'off',
            'summary' => 'Marked lapsed.test as NOT on a care plan (Bill.com sync).', 'details' => ['previous' => true, 'now' => false, 'source' => 'bill_com'],
            'ok' => true, 'actor' => 'scheduled', 'ran_at' => Carbon::parse('2026-12-01 01:30:00')]);
        $schedule = ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['client@lapsed.test'], 'is_enabled' => true, 'last_sent_at' => Carbon::parse('2026-11-01 06:10'),
            'next_run_at' => Carbon::parse('2026-12-01 00:00:00'),
        ]);
        checkedCoreFiles($site);

        $this->artisan('clockwork:send-client-reports')->assertSuccessful();

        $report = ClientReport::query()->where('schedule_id', $schedule->id)->sole();
        expect($report->period_start->toDateString())->toBe('2026-11-01')
            ->and($report->sections_data['meta']['review_reasons'])->toContain('The care plan was switched off Nov 30, 8:30 PM EST, when this period had ended. The period was covered, but confirm the client should still get this report.');
        Mail::assertNothingSent();
    });

    it('still skips a site whose care plan was already off during the month', function () {
        $this->travelTo(Carbon::parse('2026-12-01 06:00:00'));
        $site = reportableSite(['domain' => 'off-all-month.test', 'care_plan_enabled' => false]);
        ActionLog::create(['site_id' => $site->id, 'action_type' => ActionLog::TYPE_CARE_PLAN_TOGGLED, 'target' => 'off',
            'summary' => 'off', 'details' => ['previous' => true, 'now' => false], 'ok' => true, 'actor' => 'manual', 'ran_at' => Carbon::parse('2026-10-20 12:00:00')]);
        ClientReportSchedule::create([
            'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
            'recipients' => ['client@off.test'], 'is_enabled' => true, 'next_run_at' => Carbon::parse('2026-12-01 00:00:00'),
        ]);

        $this->artisan('clockwork:send-client-reports')->assertSuccessful();

        expect(ClientReport::count())->toBe(0);
    });
});

it('merges the pushed recipients into the snapshot as it is now, not as the run loaded it', function () {
    $site = reportableSite(['domain' => 'snap.test', 'companion_installed' => true, 'companion_secret' => str_repeat('s', 64),
        'companion_snapshot' => ['marker' => 'loaded-by-the-run']]);
    $schedule = ClientReportSchedule::create([
        'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
        'recipients' => ['client@snap.test'], 'is_enabled' => true,
    ]);
    // The nightly refresh lands after the run loaded the site.
    Site::query()->whereKey($site->id)->update(['companion_snapshot' => json_encode(['marker' => 'refreshed-since'])]);
    Http::fake(['snap.test/*' => Http::response(['client_notifications' => ['report_recipients' => ['client@snap.test']]])]);

    expect(app(ReportRecipientsSyncService::class)->pushToSite($site, $schedule))->toBeTrue();

    expect($site->fresh()->companion_snapshot)->toMatchArray(['marker' => 'refreshed-since'])
        ->and($site->fresh()->companion_snapshot['client_notifications']['report_recipients'])->toBe(['client@snap.test']);
});

it('lets the next morning\'s report run go ahead after a run died holding its overlap lock', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $e) => str_ends_with((string) $e->command, 'clockwork:send-client-reports'));

    expect($event)->not->toBeNull()
        ->and($event->withoutOverlapping)->toBeTrue()
        // Well under a day, so a lock left on the 1st has gone by the 2nd's 06:00 run.
        ->and($event->expiresAt)->toBeLessThan(24 * 60)
        ->and($event->expiresAt)->toBe(ClientReportsServiceProvider::RUN_LOCK_MINUTES);
});

it('takes a weekly request from wp-admin as monthly, says so, and tells WordPress', function () {
    Http::fake(['*' => Http::response(['ok' => true], 200)]);
    $site = reportableSite(['domain' => 'weekly-asked.example.com', 'companion_installed' => true, 'companion_secret' => 'secret']);
    $schedule = ClientReportSchedule::create([
        'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
        'recipients' => ['jane@weekly-asked.example.com'], 'is_enabled' => true, 'recipients_changed_at' => now()->subDay(),
    ]);

    app(ReportRecipientsSyncService::class)->reconcileFromSnapshot($site, [
        'client_notifications' => [
            'report_recipients' => ['jane@weekly-asked.example.com', 'joe@weekly-asked.example.com'],
            'report_frequency' => 'weekly', 'report_enabled' => true,
            'report_recipients_updated_at' => now()->toIso8601String(), 'report_recipients_updated_by' => 'wp_admin',
        ],
    ]);

    expect($schedule->refresh()->frequency)->toBe('monthly')
        ->and(ActionLog::query()->where('action_type', 'client_report_recipients_synced')->sole()->summary)
        ->toContain('WordPress asked for weekly reports; reports are monthly');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/client-notifications') && $request['report_frequency'] === 'monthly');
});

it('turns weekly schedules into monthly ones, next run on the 1st', function () {
    $this->travelTo(Carbon::parse('2026-11-11 09:00:00'));
    $site = reportableSite();
    $id = DB::table('client_report_schedules')->insertGetId([
        'site_id' => $site->id, 'frequency' => 'weekly', 'delivery_mode' => 'auto', 'recipients' => '["jane@example.com"]',
        'is_enabled' => true, 'next_run_at' => '2026-11-16 00:00:00', 'recipients_changed_at' => '2026-10-01 00:00:00',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    (require base_path('modules/ClientReports/database/migrations/2026_11_11_130400_make_weekly_client_report_schedules_monthly.php'))->up();

    $row = DB::table('client_report_schedules')->find($id);
    expect($row->frequency)->toBe('monthly')
        ->and(Carbon::parse($row->next_run_at)->toDateTimeString())->toBe('2026-12-01 00:00:00')
        ->and(Carbon::parse($row->recipients_changed_at)->toDateString())->toBe('2026-10-01');
});
