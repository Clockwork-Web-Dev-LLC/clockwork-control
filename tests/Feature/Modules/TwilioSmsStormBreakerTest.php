<?php

use App\Models\NotificationLog;
use App\Models\NotificationRecipient;
use App\Models\Site;
use App\Services\Chat\ChatNotifier;
use App\Services\Twilio\OnCallResolver;
use Illuminate\Support\Facades\Mail;
use Modules\Twilio\TwilioClient;
use Modules\Twilio\TwilioSmsNotifier;

/**
 * Builds a notifier around a Twilio double that records every SMS, and a
 * chat double that records every free-text warning.
 *
 * @return array{0: TwilioSmsNotifier, 1: ArrayObject<int, array{to: string, body: string}>, 2: ArrayObject<int, string>}
 */
function twilioStormNotifier(): array
{
    $sent = new ArrayObject;
    $chatMessages = new ArrayObject;

    $twilio = Mockery::mock(TwilioClient::class);
    $twilio->shouldReceive('isConfigured')->andReturn(true);
    $twilio->shouldReceive('sms')->andReturnUsing(function (string $to, string $body) use ($sent) {
        $sent[] = ['to' => $to, 'body' => $body];

        return ['sid' => 'SM'.count($sent), 'status' => 'queued'];
    });

    $chat = Mockery::mock(ChatNotifier::class);
    $chat->shouldReceive('send')->andReturnUsing(function (string $message) use ($chatMessages) {
        $chatMessages[] = $message;

        return true;
    });

    return [new TwilioSmsNotifier($twilio, app(OnCallResolver::class), $chat), $sent, $chatMessages];
}

function twilioStormCarePlanSite(string $domain): Site
{
    return Site::factory()->create(['domain' => $domain, 'care_plan_enabled' => true]);
}

describe('TwilioSmsNotifier storm breaker', function () {
    beforeEach(function () {
        Mail::fake();
        config(['clockwork.alerts.email' => 'ops@example.com']);
    });

    it('does not trip on the messages of one ordinary outage: the next site still pages on-call', function () {
        NotificationRecipient::factory()->team()->create(['phone' => '+15555550001']);
        NotificationRecipient::factory()->team()->create(['phone' => '+15555550002']);
        [$notifier, $sent] = twilioStormNotifier();

        $first = twilioStormCarePlanSite('first.example.com');
        $second = twilioStormCarePlanSite('second.example.com');

        // One outage, two on-call recipients, down + up = 4 successful SMS.
        expect($notifier->siteWentDown($first, 500, null))->toBeTrue();
        expect($notifier->siteWentUp($first, 120))->toBeTrue();
        expect($sent)->toHaveCount(4);

        // A different site going down right after must still page.
        expect($notifier->siteWentDown($second, 502, null))->toBeTrue();
        expect($sent)->toHaveCount(6);
        expect(NotificationLog::where('event', NotificationLog::EVENT_SMS_STORM_PAUSED)->exists())->toBeFalse();
    });

    it('client-subscriber messages never count toward the on-call breaker', function () {
        NotificationRecipient::factory()->team()->create(['phone' => '+15555550001']);
        [$notifier, $sent] = twilioStormNotifier();

        $first = twilioStormCarePlanSite('first.example.com');
        $clients = NotificationRecipient::factory()->client()->count(3)->create(['notify_email' => false]);
        $first->notificationRecipients()->attach($clients->pluck('id'));

        // 1 on-call + 3 client SMS for one site.
        $notifier->siteWentDown($first, 500, null);
        expect($sent)->toHaveCount(4);

        $second = twilioStormCarePlanSite('second.example.com');
        expect($notifier->siteWentDown($second, 500, null))->toBeTrue();
        expect($sent)->toHaveCount(5);
    });

    it('pauses pages once the threshold of distinct sites is reached, and still tells on-call by SMS, chat and email', function () {
        config(['clockwork.twilio.storm_site_threshold' => 2]);
        NotificationRecipient::factory()->team()->create(['phone' => '+15555550001']);
        [$notifier, $sent, $chat] = twilioStormNotifier();

        $notifier->siteWentDown(twilioStormCarePlanSite('one.example.com'), 500, null);
        $notifier->siteWentDown(twilioStormCarePlanSite('two.example.com'), 500, null);
        expect($sent)->toHaveCount(2);

        $third = twilioStormCarePlanSite('three.example.com');
        expect($notifier->siteWentDown($third, 500, null))->toBeFalse();

        // One summary SMS to on-call, no per-site page.
        expect($sent)->toHaveCount(3);
        expect($sent[2]['body'])->toContain('SMS paging is paused')->not->toContain('three.example.com');
        expect($chat)->toHaveCount(1);
        expect($chat[0])->toContain('SMS storm detected');

        // The withheld page reaches the alerts mailbox and the audit log.
        $this->assertDatabaseHas('notification_log', [
            'site_id' => $third->id,
            'event' => TwilioSmsNotifier::EVENT_TEAM_PAGE_SUPPRESSED,
        ]);
        $this->assertDatabaseHas('notification_log', [
            'site_id' => $third->id,
            'event' => NotificationLog::EVENT_FALLBACK_EMAIL,
            'ok' => true,
            'phone' => 'ops@example.com',
        ]);

        // A fourth site inside the same window: emailed, but no second summary.
        $fourth = twilioStormCarePlanSite('four.example.com');
        expect($notifier->siteWentDown($fourth, 500, null))->toBeFalse();
        expect($sent)->toHaveCount(3);
        expect($chat)->toHaveCount(1);
        $this->assertDatabaseHas('notification_log', [
            'site_id' => $fourth->id,
            'event' => NotificationLog::EVENT_FALLBACK_EMAIL,
        ]);
    });

    it('delivers the recovery for a site that was paged, and withholds it for a site whose page was withheld', function () {
        config(['clockwork.twilio.storm_site_threshold' => 2]);
        NotificationRecipient::factory()->team()->create(['phone' => '+15555550001']);
        [$notifier, $sent] = twilioStormNotifier();

        $one = twilioStormCarePlanSite('one.example.com');
        $two = twilioStormCarePlanSite('two.example.com');
        $three = twilioStormCarePlanSite('three.example.com');
        $notifier->siteWentDown($one, 500, null);
        $notifier->siteWentDown($two, 500, null);
        $notifier->siteWentDown($three, 500, null); // withheld + summary
        expect($sent)->toHaveCount(3);

        expect($notifier->siteWentUp($one, 60))->toBeTrue();
        expect($sent)->toHaveCount(4);
        expect($sent[3]['body'])->toContain('one.example.com');

        expect($notifier->siteWentUp($three, 60))->toBeFalse();
        expect($sent)->toHaveCount(4);
    });

    it('resumes paging once the storm window has passed', function () {
        config(['clockwork.twilio.storm_site_threshold' => 2]);
        NotificationRecipient::factory()->team()->create(['phone' => '+15555550001']);
        [$notifier, $sent] = twilioStormNotifier();

        $notifier->siteWentDown(twilioStormCarePlanSite('one.example.com'), 500, null);
        $notifier->siteWentDown(twilioStormCarePlanSite('two.example.com'), 500, null);

        $this->travel(11)->minutes();

        expect($notifier->siteWentDown(twilioStormCarePlanSite('three.example.com'), 500, null))->toBeTrue();
        expect($sent)->toHaveCount(3);
        expect($sent[2]['body'])->toContain('three.example.com');
    });

    it('stops messaging clients once the client breaker trips and warns operators once', function () {
        config(['clockwork.twilio.client_storm_site_threshold' => 2]);
        [$notifier, $sent, $chat] = twilioStormNotifier();

        $sites = collect(['one', 'two', 'three', 'four'])->map(function (string $name) {
            $site = Site::factory()->create(['domain' => "{$name}.example.com", 'care_plan_enabled' => false]);
            $client = NotificationRecipient::factory()->client()->create(['notify_email' => false]);
            $site->notificationRecipients()->attach($client->id);

            return $site;
        });

        expect($notifier->siteWentDown($sites[0], 500, null))->toBeTrue();
        expect($notifier->siteWentDown($sites[1], 500, null))->toBeTrue();
        expect($notifier->siteWentDown($sites[2], 500, null))->toBeFalse();
        expect($notifier->siteWentDown($sites[3], 500, null))->toBeFalse();

        expect($sent)->toHaveCount(2);
        expect($chat)->toHaveCount(1);
        expect($chat[0])->toContain('Client down-alerts paused');
        $this->assertDatabaseHas('notification_log', [
            'site_id' => $sites[2]->id,
            'event' => TwilioSmsNotifier::EVENT_CLIENT_ALERT_SUPPRESSED,
        ]);

        // Recovery: told clients hear "back online", untold clients hear nothing.
        expect($notifier->siteWentUp($sites[0], 60))->toBeTrue();
        expect($notifier->siteWentUp($sites[2], 60))->toBeFalse();
        expect($sent)->toHaveCount(3);
    });
});
