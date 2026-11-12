<?php

use Illuminate\Support\Facades\DB;

/*
| --site / --server filters compare a value with the integer id column only
| when the value is all digits. MySQL casts '12-web' to 12 in such a
| comparison, so a name or domain starting with digits would also select
| row 12. SQLite does not cast, so this checks the SQL that is sent.
*/

function siteFilterIdBindings(callable $run): array
{
    $bindings = [];
    DB::listen(function ($query) use (&$bindings) {
        if (preg_match('/"id" = \?/', $query->sql)) {
            $bindings = array_merge($bindings, $query->bindings);
        }
    });
    $run();

    return $bindings;
}

it('never compares a non-numeric --site or --server value with an id column', function (string $command, array $options) {
    $bindings = siteFilterIdBindings(fn () => test()->artisan($command, $options));

    expect($bindings)->not->toContain('12-web');
})->with([
    'tail-nginx-logs --site' => ['clockwork:tail-nginx-logs', ['--site' => '12-web']],
    'refresh-companion-snapshot --site' => ['clockwork:refresh-companion-snapshot', ['--site' => '12-web']],
    'refresh-companion-snapshot --server' => ['clockwork:refresh-companion-snapshot', ['--server' => '12-web']],
]);
