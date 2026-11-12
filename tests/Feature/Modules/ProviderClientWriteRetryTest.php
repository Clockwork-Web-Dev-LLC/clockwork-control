<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Modules\GridPane\GridPaneClient;
use Modules\Kinsta\KinstaClient;
use Modules\SpinupWp\SpinupWpClient;

/*
| Provider writes (create, reboot, rotate, …) must not be re-sent after a 5xx
| or a dropped connection: the first request may already have been carried
| out. Reads still retry, and a 429 (never processed) still retries for any
| method.
*/

beforeEach(function () {
    Sleep::fake();
});

function providerWriteRetryCalls(string $method): int
{
    return count(Http::recorded(fn (Request $r) => $r->method() === $method));
}

it('does not resend a SpinupWP POST after a 500, but retries a GET', function () {
    Http::fake([
        'api.spinupwp.app/*' => Http::sequence()
            ->push(['message' => 'boom'], 500) // the POST
            ->push(['message' => 'boom'], 500) // the GET, first try
            ->push(['data' => ['id' => 1]], 200), // the GET, retried
    ]);
    $client = new SpinupWpClient(token: 'tok', viewOnly: false, retryAttempts: 2);

    expect(fn () => $client->post('/sites/1/purge-cache'))->toThrow(Exception::class);
    expect(providerWriteRetryCalls('POST'))->toBe(1);

    $client->site(1);
    expect(providerWriteRetryCalls('GET'))->toBe(2);
});

it('retries a GridPane POST only on 429', function () {
    Http::fake([
        '*' => Http::sequence()
            ->push([], 502)
            ->push([], 429, ['Retry-After-Endpoint' => '1'])
            ->push(['ok' => true], 200),
    ]);
    $client = new GridPaneClient(apiKey: 'key', viewOnly: false, retryAttempts: 3);

    expect(fn () => $client->post('/server/1/reboot'))->toThrow(Exception::class);
    expect(providerWriteRetryCalls('POST'))->toBe(1);

    $client->post('/server/1/reboot');
    expect(providerWriteRetryCalls('POST'))->toBe(3);
});

it('does not resend a Kinsta POST after a 500', function () {
    Http::fake(['*' => Http::sequence()->push([], 500)->push(['ok' => true], 200)]);
    $client = new KinstaClient(apiKey: 'key', viewOnly: false, retryAttempts: 2);

    $post = new ReflectionMethod($client, 'post');
    try {
        $post->invoke($client, '/sites/environments/env-1/ssh/set-status', ['is_enabled' => true]);
    } catch (Throwable) {
        // Failure is expected; the point is how many requests went out.
    }

    expect(providerWriteRetryCalls('POST'))->toBe(1);
});
