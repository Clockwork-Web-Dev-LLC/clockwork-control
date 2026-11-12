<?php

use App\Support\SsrfGuard;
use Illuminate\Support\Facades\Http;
use Modules\GridPane\GridPaneClient;
use Modules\Kinsta\KinstaClient;

afterEach(function () {
    SsrfGuard::allowPrivateHosts(null);
});

it('refuses a plain-HTTP GridPane base URL before sending the API key', function () {
    Http::fake();

    expect(fn () => (new GridPaneClient(apiKey: 'key', baseUrl: 'http://gridpane.example.com/api'))->get('/server'))
        ->toThrow(RuntimeException::class, 'HTTPS');
    Http::assertNothingSent();
});

it('refuses a GridPane base URL pointing at an internal address', function () {
    SsrfGuard::allowPrivateHosts(false);
    Http::fake();

    expect(fn () => (new GridPaneClient(apiKey: 'key', baseUrl: 'https://127.0.0.1/api'))->get('/server'))
        ->toThrow(Exception::class);
    Http::assertNothingSent();
});

it('only reports the Kinsta key as working when Kinsta actually accepted it', function (int $status, bool $ok) {
    Http::fake(['*' => Http::response([], $status)]);
    $client = new KinstaClient(apiKey: 'key', retryAttempts: 0);

    if ($ok) {
        expect($client->ping()['status'])->toBe($status);
    } else {
        expect(fn () => $client->ping())->toThrow(RuntimeException::class);
    }
})->with([
    'ok' => [200, true],
    'missing company' => [422, true],
    'forbidden' => [403, false],
    'rate limited' => [429, false],
    'server error' => [503, false],
]);
