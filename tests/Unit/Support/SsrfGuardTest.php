<?php

use App\Support\SsrfGuard;

afterEach(function () {
    SsrfGuard::stopFaking();
});

it('allows a normal public IP literal', function () {
    SsrfGuard::assertPublic('https://8.8.8.8/');
})->throwsNoExceptions();

it('rejects a loopback IP literal', function () {
    SsrfGuard::assertPublic('https://127.0.0.1/');
})->throws(RuntimeException::class);

it('rejects a link-local IP literal (cloud metadata range)', function () {
    SsrfGuard::assertPublic('https://169.254.169.254/');
})->throws(RuntimeException::class);

it('rejects an RFC1918 private IP literal', function () {
    SsrfGuard::assertPublic('https://10.0.0.5/');
})->throws(RuntimeException::class);

it('rejects an IPv6 loopback literal', function () {
    SsrfGuard::assertPublic('https://[::1]/');
})->throws(RuntimeException::class);

it('rejects an IPv6 loopback literal even when DNS faking is active', function () {
    SsrfGuard::fake();

    SsrfGuard::assertPublic('https://[::1]/');
})->throws(RuntimeException::class);

it('rejects CGNAT and NAT64 metadata literals', function (string $url) {
    SsrfGuard::fake();

    SsrfGuard::assertPublic($url);
})->with([
    'https://100.64.0.1/',
    'https://[64:ff9b::a9fe:a9fe]/',
    'https://[::ffff:169.254.169.254]/',
])->throws(RuntimeException::class);

it('rejects non-HTTP schemes', function () {
    SsrfGuard::assertPublic('file:///etc/passwd');
})->throws(InvalidArgumentException::class);

it('rejects a URL with no host', function () {
    SsrfGuard::assertPublic('not-a-url');
})->throws(InvalidArgumentException::class);

it('rejects a hostname that resolves to a private IP when faked', function () {
    SsrfGuard::fake(['evil.example' => ['10.0.0.5']]);

    SsrfGuard::assertPublic('https://evil.example/');
})->throws(RuntimeException::class);

it('allows a hostname that resolves to a public IP when faked', function () {
    SsrfGuard::fake(['safe.example' => ['93.184.216.34']]);

    SsrfGuard::assertPublic('https://safe.example/');
})->throwsNoExceptions();

it('defaults unmapped hostnames to a safe public IP while faking', function () {
    SsrfGuard::fake();

    SsrfGuard::assertPublic('https://anything-at-all.example/');
})->throwsNoExceptions();

it('permits private IP literals when allowPrivateHosts is enabled', function () {
    SsrfGuard::allowPrivateHosts(true);

    SsrfGuard::assertPublic('https://192.168.1.1/');
    SsrfGuard::assertPublic('https://10.0.0.1/');
})->throwsNoExceptions();

it('resolves a host whose AAAA query fails as long as its A record resolves', function () {
    SsrfGuard::useDnsQuery(fn (string $host, int $type) => $type === DNS_A ? [['ip' => '1.1.1.1']] : false);

    expect(SsrfGuard::assertPublic('https://v4only.example/'))->toBe(['1.1.1.1']);
});

it('still fails when neither A nor AAAA resolves', function () {
    SsrfGuard::useDnsQuery(fn () => false);

    SsrfGuard::assertPublic('https://nowhere.example/');
})->throws(RuntimeException::class, 'Could not resolve host');

it('rejects a host when either record family points somewhere private', function () {
    SsrfGuard::useDnsQuery(fn (string $host, int $type) => $type === DNS_A ? [['ip' => '1.1.1.1']] : [['ipv6' => 'fd00::1']]);

    SsrfGuard::assertPublic('https://mixed.example/');
})->throws(RuntimeException::class, 'fd00::1');

it('accepts a DNS64-synthesised address for a public IPv4 host', function () {
    SsrfGuard::useDnsQuery(fn (string $host, int $type) => $type === DNS_A ? [['ip' => '8.8.8.8']] : [['ipv6' => '64:ff9b::808:808']]);

    expect(SsrfGuard::assertPublic('https://dns64.example/'))->toBe(['8.8.8.8', '64:ff9b::808:808']);
});

it('rejects a local-use NAT64 address', function () {
    SsrfGuard::assertPublic('https://[64:ff9b:1::a9fe:a9fe]/');
})->throws(RuntimeException::class);

it('pins the validated addresses for cURL so the name is not resolved twice', function () {
    SsrfGuard::fake(['pinned.example' => ['9.9.9.9', '2001:4860:4860::8888']]);

    expect(SsrfGuard::pinnedOptions('https://pinned.example/wp-json/x'))
        ->toBe(['curl' => [CURLOPT_RESOLVE => ['pinned.example:443:9.9.9.9,[2001:4860:4860::8888]']]]);
    expect(SsrfGuard::pinnedOptions('https://pinned.example:8443/'))
        ->toBe(['curl' => [CURLOPT_RESOLVE => ['pinned.example:8443:9.9.9.9,[2001:4860:4860::8888]']]]);
});

it('pins nothing for an IP literal or when private hosts are allowed, and still refuses a private host', function () {
    SsrfGuard::fake(['private.example' => ['10.0.0.5']]);

    expect(SsrfGuard::pinnedOptions('https://8.8.8.8/'))->toBe([]);
    expect(fn () => SsrfGuard::pinnedOptions('https://private.example/'))->toThrow(RuntimeException::class);

    SsrfGuard::allowPrivateHosts();
    expect(SsrfGuard::pinnedOptions('https://private.example/'))->toBe([]);
});
