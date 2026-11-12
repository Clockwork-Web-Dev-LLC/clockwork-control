<?php

use App\Models\Site;
use Illuminate\Support\Facades\DB;

/*
| MySQL casts '12-web' to 12 when comparing it with an integer column, so
| where('id', '12-web') selects row 12. SQLite does not, so these tests check
| the query itself: a value that is not all digits must never be compared
| with the id column.
*/

/**
 * Run the command and return every executed query on `sites` whose bindings
 * include $value, as [sql, bindings] pairs.
 *
 * @return list<array{0: string, 1: array<int, mixed>}>
 */
function numericIdLookupQueries(string $command, string $value): array
{
    $seen = [];
    DB::listen(function ($query) use (&$seen, $value) {
        if (str_contains($query->sql, '"sites"') && in_array($value, $query->bindings, true)) {
            $seen[] = [$query->sql, $query->bindings];
        }
    });

    test()->artisan($command)->assertSuccessful();

    return $seen;
}

it('never compares a non-numeric --site value with the id column', function () {
    Site::factory()->create(['domain' => '12-web', 'uptime_monitoring_enabled' => true, 'uptime_state' => 'up']);

    $queries = numericIdLookupQueries('clockwork:backfill-uptime-seed --site=12-web --dry-run', '12-web');

    expect($queries)->not->toBeEmpty();
    foreach ($queries as [$sql]) {
        expect($sql)->not->toContain('"id" = ?');
    }
});

it('still selects a site by an all-digit id', function () {
    $site = Site::factory()->create(['domain' => 'by-id.example.com', 'uptime_monitoring_enabled' => true, 'uptime_state' => 'up']);

    $this->artisan("clockwork:backfill-uptime-seed --site={$site->id} --dry-run")
        ->expectsOutputToContain('seed → by-id.example.com')
        ->assertSuccessful();
});
