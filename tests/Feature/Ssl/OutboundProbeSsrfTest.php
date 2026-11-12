<?php

namespace Tests\Feature\Ssl;

use App\Models\Site;
use App\Services\Ssl\LiveCertProbe;
use App\Support\SsrfGuard;
use Illuminate\Support\Facades\Http;

/*
| Probes that connect to a site's domain apply the same private-address
| refusal as every other outbound request to a client-supplied host.
*/

afterEach(function () {
    SsrfGuard::stopFaking();
});

it('does not open a TLS connection to a site domain that resolves to a private address', function () {
    SsrfGuard::stopFaking();
    $asked = [];
    SsrfGuard::useDnsQuery(function (string $host, int $type) use (&$asked) {
        $asked[] = $host;

        return $type === DNS_A ? [['ip' => '169.254.169.254']] : [];
    });

    expect((new LiveCertProbe(1))->expiryFor('metadata.example'))->toBeNull();
    expect($asked)->toContain('metadata.example');
});

it('canary health check refuses a site whose domain resolves to a private address', function () {
    SsrfGuard::fake(['internal-canary.example' => ['10.0.0.8']]);
    Http::fake();
    Site::factory()->create(['domain' => 'internal-canary.example', 'companion_installed' => true, 'is_inactive' => false]);

    $this->artisan('clockwork:verify-canary-health', ['--all-installed' => true])
        ->assertFailed()
        ->expectsOutputToContain('private/reserved address');

    Http::assertNothingSent();
});

it('canary health check pins the resolved address for the request', function () {
    SsrfGuard::fake(['public-canary.example' => ['9.9.9.9']]);
    $seen = new \ArrayObject;
    Http::globalMiddleware(fn (callable $handler) => function ($request, array $options) use ($handler, $seen) {
        $seen->append($options['curl'][CURLOPT_RESOLVE] ?? null);

        return $handler($request, $options);
    });
    Http::fake(['*' => Http::response('ok', 200)]);
    Site::factory()->create(['domain' => 'public-canary.example', 'companion_installed' => true, 'is_inactive' => false]);

    $this->artisan('clockwork:verify-canary-health', ['--all-installed' => true])->assertSuccessful();

    expect($seen->count())->toBe(2);
    expect($seen->getArrayCopy())->each->toBe(['public-canary.example:443:9.9.9.9']);
});
