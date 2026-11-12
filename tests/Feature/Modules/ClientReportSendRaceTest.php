<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Modules\ClientReports\Models\ClientReport;
use Modules\ClientReports\Models\ClientReportSchedule;
use Modules\ClientReports\Services\ClientReportCompiler;
use Modules\ClientReports\Services\ClientReportSender;
use Modules\ClientReports\Services\ReportNotSendableException;
use Modules\ClientReports\Services\ScheduledReportRunner;

/*
| Sending a report and recompiling it (which replaces it with a newer copy)
| must never overlap: a report replaced mid-send would be marked sent over
| "superseded" while its newer copy sat Ready, and the next bulk send would
| email the client a second copy.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-03 09:00:00'));
    // Don't wait two minutes for a lock in a test.
    app()->bind(ClientReportSender::class, fn () => new class extends ClientReportSender
    {
        protected function lockWaitSeconds(): int
        {
            return 0;
        }
    });
});

function sendRaceReport(string $domain): ClientReport
{
    $site = Site::factory()->carePlan()->create([
        'domain' => $domain, 'hosting_provider' => Site::HOSTING_PROVIDER_CUSTOM, 'backup_relay_enabled' => false,
        'companion_installed' => false, 'uptime_last_checked_at' => now(), 'created_at' => now()->subYear(),
    ]);
    cleanSecurityScans($site);
    $schedule = ClientReportSchedule::create([
        'site_id' => $site->id, 'frequency' => ClientReportSchedule::FREQUENCY_MONTHLY, 'delivery_mode' => ClientReportSchedule::MODE_AUTO,
        'recipients' => ["client@{$domain}"], 'is_enabled' => true, 'next_run_at' => Carbon::parse('2027-01-01'),
    ]);

    return ClientReport::create([
        'site_id' => $site->id, 'schedule_id' => $schedule->id, 'title' => 'Maintenance Report (Nov 2026)',
        'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
        'sections_data' => ['meta' => ['schema_version' => ClientReportCompiler::SCHEMA_VERSION]],
        'client_email' => "client@{$domain}", 'status' => ClientReport::STATUS_GENERATED,
    ]);
}

it('does not let a recompile replace a report while it is being emailed', function () {
    $report = sendRaceReport('mid-send.test');
    $recompileError = null;
    // The operator presses Recompile while the send is talking to the mail server.
    Event::listen(MessageSending::class, function () use ($report, &$recompileError) {
        try {
            app(ScheduledReportRunner::class)->recompile(ClientReport::find($report->id));
        } catch (Throwable $e) {
            $recompileError = $e;
        }
    });

    $failed = app(ClientReportSender::class)->send($report, ['client@mid-send.test']);

    expect($failed)->toBe([])
        ->and($recompileError)->toBeInstanceOf(LockTimeoutException::class)
        ->and($report->refresh()->status)->toBe(ClientReport::STATUS_SENT)
        // No newer live copy waiting to be sent a second time.
        ->and(ClientReport::query()->where('schedule_id', $report->schedule_id)->count())->toBe(1);
});

it('sends nothing when a recompile replaced the report while the send waited', function () {
    Mail::fake();
    $report = sendRaceReport('replaced-meanwhile.test');
    $loadedBeforeRecompile = ClientReport::find($report->id);

    $newer = app(ScheduledReportRunner::class)->recompile($report)->report;

    expect(fn () => app(ClientReportSender::class)->send($loadedBeforeRecompile, ['client@replaced-meanwhile.test']))
        ->toThrow(ReportNotSendableException::class);
    Mail::assertNothingSent();
    expect($report->refresh()->status)->toBe(ClientReport::STATUS_SUPERSEDED)
        ->and($report->sent_to)->toBeEmpty()
        ->and($newer->refresh()->status)->toBe(ClientReport::STATUS_GENERATED);
});

it('tells the operator, and skips it in a bulk send, when the report was replaced meanwhile', function () {
    Mail::fake();
    $report = sendRaceReport('replaced-bulk.test');
    $this->mock(ClientReportSender::class, fn ($mock) => $mock->shouldReceive('send')->andThrow(new ReportNotSendableException('A newer report for this period replaced this one while it waited to be sent.')));

    $this->actingAs(User::factory()->create())
        ->post(route('client-reports.send', $report))
        ->assertSessionHas('status_error', fn (string $m) => str_contains($m, 'replaced this one'));

    $this->post(route('client-reports.send-many'), ['scope' => 'selected', 'ids' => [$report->id], 'period' => '2026-11'])
        ->assertSessionHas('status', fn (string $m) => str_contains($m, 'Sent 0 reports. Skipped 1'));
    Mail::assertNothingSent();
});
