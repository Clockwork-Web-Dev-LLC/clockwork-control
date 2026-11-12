<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/*
| The nightly chain (snapshot refresh → update loop at 01:30
| America/New_York, jobs done by 06:00 ET) and the events that depend on it.
*/

function nightlyScheduledEvent(string $command): Event
{
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $e) => str_ends_with(trim((string) preg_replace("/^.*artisan'?\\s+/", '', (string) $e->command)), $command));

    expect($events)->toHaveCount(1);

    return $events->first();
}

it('runs the hour-long snapshot refresh in the background with an overlap lock that outlives it', function () {
    $event = nightlyScheduledEvent('clockwork:refresh-companion-snapshot');

    expect($event->runInBackground)->toBeTrue()
        ->and($event->expiresAt)->toBeGreaterThanOrEqual(180)
        ->and($event->timezone)->toBe('America/New_York');
});

it('pushes update exceptions after that night\'s updates and summary, in the same time zone', function () {
    $push = nightlyScheduledEvent('clockwork:push-update-exceptions');
    $summary = nightlyScheduledEvent('clockwork:nightly-update-summary');

    expect($push->timezone)->toBe('America/New_York')
        ->and($summary->timezone)->toBe('America/New_York');

    [$pushMin, $pushHour] = explode(' ', $push->expression);
    [$sumMin, $sumHour] = explode(' ', $summary->expression);

    expect((int) $pushHour * 60 + (int) $pushMin)->toBeGreaterThan((int) $sumHour * 60 + (int) $sumMin);
});
