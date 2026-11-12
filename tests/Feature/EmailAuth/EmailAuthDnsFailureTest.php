<?php

use App\Services\Chat\ChatNotifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Modules\EmailAuth\Contracts\DnsTxtResolver;
use Modules\EmailAuth\Models\EmailAuthCheck;
use Modules\EmailAuth\Models\EmailAuthDomain;
use Modules\EmailAuth\Services\DohDnsTxtResolver;
use Modules\EmailAuth\Services\EmailAuthScanner;
use Modules\EmailAuth\Support\DnsLookupFailed;

/*
| A DNS lookup that fails says nothing about the domain. It must not be
| recorded as "no SPF, no DMARC, no MX" (overall FAIL), alert the team, or
| become the basis of a client notice.
*/

beforeEach(function () {
    $this->app->instance(DnsTxtResolver::class, new DohDnsTxtResolver);
});

function dnsFailureBothResolversDown(): void
{
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
}

it('raises a lookup failure instead of answering "no records" when both DoH endpoints time out', function () {
    dnsFailureBothResolversDown();
    $resolver = new DohDnsTxtResolver;

    expect(fn () => $resolver->resolveTxt('example.com'))->toThrow(DnsLookupFailed::class)
        ->and(fn () => $resolver->resolveMx('example.com'))->toThrow(DnsLookupFailed::class);
});

it('still answers "no records" for NXDOMAIN and for a name with no data', function () {
    Http::fake([
        'cloudflare-dns.com/*' => Http::sequence()
            ->push(['Status' => 3], 200)
            ->push(['Status' => 0, 'Answer' => []], 200),
    ]);
    $resolver = new DohDnsTxtResolver;

    expect($resolver->resolveTxt('missing.example.com'))->toBe([])
        ->and($resolver->resolveMx('example.com'))->toBe([]);
});

it('asks the second resolver when the first answers SERVFAIL', function () {
    Http::fake([
        'cloudflare-dns.com/*' => Http::response(['Status' => 2], 200),
        'dns.google/*' => Http::response(['Status' => 0, 'Answer' => [['data' => '"v=spf1 -all"']]], 200),
    ]);

    expect((new DohDnsTxtResolver)->resolveTxt('example.com'))->toBe(['v=spf1 -all']);
});

it('keeps the previous result, records nothing and sends no alert when the scan\'s lookups fail', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-08 03:00:00'));
    $domain = EmailAuthDomain::create(['domain' => 'steady.example.com', 'last_overall_status' => EmailAuthCheck::STATUS_PASS, 'last_checked_at' => now()->subWeek()]);
    $previous = EmailAuthCheck::create([
        'domain' => 'steady.example.com', 'overall_status' => EmailAuthCheck::STATUS_PASS, 'spf_status' => 'pass',
        'dmarc_status' => 'pass', 'dkim_status' => 'pass', 'mx_present' => true, 'findings' => [], 'checked_at' => now()->subWeek(),
    ]);
    $chat = Mockery::mock(ChatNotifier::class);
    $chat->shouldNotReceive('emailAuthDegraded');
    $this->app->instance(ChatNotifier::class, $chat);
    dnsFailureBothResolversDown();

    $check = app(EmailAuthScanner::class)->scan('steady.example.com');

    expect($check->exists)->toBeFalse()
        ->and($check->overall_status)->toBe(EmailAuthCheck::STATUS_UNKNOWN)
        ->and($check->error)->toContain('lookup for steady.example.com failed')
        ->and(EmailAuthCheck::query()->where('domain', 'steady.example.com')->count())->toBe(1)
        ->and($domain->refresh()->latestCheck->id)->toBe($previous->id)
        ->and($domain->last_overall_status)->toBe(EmailAuthCheck::STATUS_PASS);
});

it('treats an SPF include that cannot be looked up as unknown, not as a pass', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveMx')->andReturn([['priority' => 10, 'target' => 'mx.example.net']]);
    $resolver->shouldReceive('resolveTxt')->with('include-down.example.com')->andReturn(['v=spf1 include:_spf.example.net -all']);
    $resolver->shouldReceive('query')->with('_spf.example.net', 'TXT')->andReturn(['status' => DnsTxtResolver::STATUS_ERROR, 'records' => [], 'error' => 'SERVFAIL']);
    $resolver->shouldReceive('resolveTxt')->andReturn([]);
    $this->app->instance(DnsTxtResolver::class, $resolver);

    $check = app(EmailAuthScanner::class)->scan('include-down.example.com');

    expect($check->overall_status)->toBe(EmailAuthCheck::STATUS_UNKNOWN)
        ->and(EmailAuthCheck::query()->where('domain', 'include-down.example.com')->exists())->toBeFalse();
});

it('reports domains that could not be checked in the fleet command', function () {
    dnsFailureBothResolversDown();

    $this->artisan('clockwork:check-email-auth', ['--domain' => 'example.com'])
        ->expectsOutputToContain('Could not check example.com')
        ->assertFailed();
});
