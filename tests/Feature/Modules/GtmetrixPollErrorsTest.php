<?php

use App\Models\Site;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\GTmetrix\GtmetrixClient;
use Tests\Fixtures\GtmetrixFixtures;

it('stops polling a GTmetrix test on a permanent HTTP error instead of waiting out the timeout', function () {
    Http::fake([
        'gtmetrix.com/api/2.0/tests' => Http::response(GtmetrixFixtures::testSubmitted()),
        'gtmetrix.com/api/2.0/tests/*' => Http::response(['errors' => [['title' => 'Not found']]], 404),
    ]);
    $client = new GtmetrixClient(apiKey: 'gt-key', pollInterval: 0, pollMaxAttempts: 10);

    $result = $client->scanSite(Site::factory()->make(['domain' => 'example.com']));

    expect($result->isOk())->toBeFalse()
        ->and((string) $result->error)->toContain('HTTP 404');
    expect(count(Http::recorded(fn (Request $r) => $r->method() === 'GET')))->toBe(1);
});

it('keeps polling through a temporary 503', function () {
    Http::fake([
        'gtmetrix.com/api/2.0/tests' => Http::response(GtmetrixFixtures::testSubmitted()),
        'gtmetrix.com/api/2.0/tests/*' => Http::sequence()
            ->push([], 503)
            ->push(GtmetrixFixtures::completedReport()),
    ]);
    $client = new GtmetrixClient(apiKey: 'gt-key', pollInterval: 0, pollMaxAttempts: 5);

    expect($client->scanSite(Site::factory()->make(['domain' => 'example.com']))->isOk())->toBeTrue();
});
