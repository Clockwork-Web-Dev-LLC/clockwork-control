<?php

use Modules\EmailAuth\Contracts\DnsTxtResolver;
use Modules\EmailAuth\Services\SpfValidator;
use Tests\TestCase;

uses(TestCase::class);

test('valid SPF record passes validation', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn(['v=spf1 include:_spf.google.com ~all']);

    $resolver->shouldReceive('query')
        ->with('_spf.google.com', 'TXT')
        ->andReturn([
            'status' => DnsTxtResolver::STATUS_OK,
            'records' => ['v=spf1 ip4:192.0.2.0/24 ~all'],
        ]);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('pass');
    expect($result['lookup_count'])->toBe(1);
    expect($result['findings'])->toBeEmpty();
});

test('missing SPF record produces fail finding', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn([]);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('fail');
    expect($result['findings'])->toHaveCount(1);
    expect($result['findings'][0]['code'])->toBe('spf_missing');
});

test('duplicate SPF records produce fail finding per RFC 7208', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn([
            'v=spf1 include:_spf.google.com ~all',
            'v=spf1 include:mail.zendesk.com ~all',
        ]);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('fail');
    expect($result['findings'][0]['code'])->toBe('spf_duplicate');
});

test('SPF exceeding 10 DNS lookups produces fail finding', function () {
    // 11 mechanisms causing DNS lookups (e.g. 11 includes)
    $includes = [];
    for ($i = 1; $i <= 11; $i++) {
        $includes[] = "include:service{$i}.com";
    }
    $spfRecord = 'v=spf1 '.implode(' ', $includes).' ~all';

    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn([$spfRecord]);

    for ($i = 1; $i <= 11; $i++) {
        $resolver->shouldReceive('query')
            ->with("service{$i}.com", 'TXT')
            ->andReturn([
                'status' => DnsTxtResolver::STATUS_OK,
                'records' => ['v=spf1 ip4:198.51.100.0/24 ~all'],
            ]);
    }

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('fail');
    expect($result['lookup_count'])->toBe(11);
    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_too_many_lookups');
});

test('SPF include circular loop is detected and fails', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn(['v=spf1 include:loop-a.com ~all']);

    $resolver->shouldReceive('query')
        ->with('loop-a.com', 'TXT')
        ->andReturn([
            'status' => DnsTxtResolver::STATUS_OK,
            'records' => ['v=spf1 include:loop-b.com ~all'],
        ]);

    $resolver->shouldReceive('query')
        ->with('loop-b.com', 'TXT')
        ->andReturn([
            'status' => DnsTxtResolver::STATUS_OK,
            'records' => ['v=spf1 include:loop-a.com ~all'], // Loop back to A
        ]);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('fail');
    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_include_loop');
});

test('SPF with more than 2 void lookups produces warning finding', function () {
    $spfRecord = 'v=spf1 include:void1.com include:void2.com include:void3.com ~all';

    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn([$spfRecord]);

    $resolver->shouldReceive('query')
        ->with('void1.com', 'TXT')
        ->andReturn(['status' => DnsTxtResolver::STATUS_NXDOMAIN, 'records' => []]);

    $resolver->shouldReceive('query')
        ->with('void2.com', 'TXT')
        ->andReturn(['status' => DnsTxtResolver::STATUS_NO_DATA, 'records' => []]);

    $resolver->shouldReceive('query')
        ->with('void3.com', 'TXT')
        ->andReturn(['status' => DnsTxtResolver::STATUS_NXDOMAIN, 'records' => []]);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('warn');
    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_too_many_void_lookups');
});

test('permissive +all qualifier fails validation', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn(['v=spf1 ip4:192.0.2.1 +all']);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('fail');
    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_permissive_all');
});

test('neutral ?all qualifier generates warning finding', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn(['v=spf1 ip4:192.0.2.1 ?all']);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('warn');
    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_neutral_all');
});

test('deprecated ptr mechanism generates warning finding', function () {
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')
        ->with('example.com')
        ->andReturn(['v=spf1 ptr:mail.example.com -all']);

    $validator = new SpfValidator($resolver);
    $result = $validator->validate('example.com');

    expect($result['status'])->toBe('warn');
    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_ptr_deprecated');
});

/**
 * A resolver answering TXT queries from $zone (name => records); names not
 * in it have no records.
 *
 * @param  array<string, list<string>>  $zone
 */
function spfZoneResolver(array $zone): DnsTxtResolver
{
    $resolver = Mockery::mock(DnsTxtResolver::class);
    $resolver->shouldReceive('resolveTxt')->andReturnUsing(fn (string $name) => $zone[$name] ?? []);
    $resolver->shouldReceive('query')->andReturnUsing(fn (string $name) => isset($zone[$name])
        ? ['status' => DnsTxtResolver::STATUS_OK, 'records' => $zone[$name], 'error' => null]
        : ['status' => DnsTxtResolver::STATUS_NXDOMAIN, 'records' => [], 'error' => null]);

    return $resolver;
}

test('a record that ends in redirect= takes the terminal qualifier of the redirect target', function () {
    $result = (new SpfValidator(spfZoneResolver([
        'example.com' => ['v=spf1 redirect=_spf.example.net'],
        '_spf.example.net' => ['v=spf1 ip4:192.0.2.0/24 -all'],
    ])))->validate('example.com');

    expect(collect($result['findings'])->pluck('code')->all())->not->toContain('spf_missing_all')
        ->and($result['status'])->toBe('pass');
});

test('a redirect target that is itself permissive, or ends without all, is still reported', function () {
    $permissive = (new SpfValidator(spfZoneResolver([
        'example.com' => ['v=spf1 include:_a.example.net redirect=_spf.example.net'],
        '_a.example.net' => ['v=spf1 ip4:198.51.100.0/24 -all'],
        '_spf.example.net' => ['v=spf1 +all'],
    ])))->validate('example.com');
    $open = (new SpfValidator(spfZoneResolver([
        'example.org' => ['v=spf1 redirect=_spf.example.org'],
        '_spf.example.org' => ['v=spf1 ip4:203.0.113.0/24'],
    ])))->validate('example.org');

    expect(collect($permissive['findings'])->pluck('code')->all())->toContain('spf_permissive_all')
        ->and(collect($open['findings'])->pluck('code')->all())->toContain('spf_missing_all');
});

test('a bare all (no qualifier) is as permissive as +all', function () {
    $result = (new SpfValidator(spfZoneResolver(['example.com' => ['v=spf1 ip4:192.0.2.1 all']])))->validate('example.com');

    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_permissive_all');
});

test('an include reached by two different routes is not a loop, and is counted each time', function () {
    $result = (new SpfValidator(spfZoneResolver([
        'example.com' => ['v=spf1 include:a.example include:b.example -all'],
        'a.example' => ['v=spf1 include:shared.example -all'],
        'b.example' => ['v=spf1 include:shared.example -all'],
        'shared.example' => ['v=spf1 ip4:192.0.2.0/24 -all'],
    ])))->validate('example.com');

    expect(collect($result['findings'])->pluck('code')->all())->not->toContain('spf_include_loop')
        ->and($result['status'])->toBe('pass')
        // a, shared (via a), b, shared (via b): receivers evaluate shared twice.
        ->and($result['lookup_count'])->toBe(4);
});

test('a shared include still counts toward the 10-lookup limit each time it is reached', function () {
    $zone = ['example.com' => ['v=spf1 include:a.example include:b.example -all'], 'shared.example' => ['v=spf1 include:l1.example include:l2.example include:l3.example include:l4.example -all']];
    foreach (['a', 'b'] as $route) {
        $zone["{$route}.example"] = ['v=spf1 include:shared.example -all'];
    }
    foreach (range(1, 4) as $leaf) {
        $zone["l{$leaf}.example"] = ['v=spf1 ip4:198.51.100.'.$leaf.' -all'];
    }

    $result = (new SpfValidator(spfZoneResolver($zone)))->validate('example.com');

    // 2 routes × (route + shared + 4 leaves) = 12.
    expect($result['lookup_count'])->toBe(12)
        ->and(collect($result['findings'])->pluck('code')->all())->toContain('spf_too_many_lookups')
        ->not->toContain('spf_include_loop');
});

test('an include that leads back to itself is still a loop', function () {
    $result = (new SpfValidator(spfZoneResolver([
        'example.com' => ['v=spf1 include:a.example -all'],
        'a.example' => ['v=spf1 include:b.example -all'],
        'b.example' => ['v=spf1 include:a.example -all'],
    ])))->validate('example.com');

    expect(collect($result['findings'])->pluck('code')->all())->toContain('spf_include_loop');
});
