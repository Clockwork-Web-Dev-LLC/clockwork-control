<?php

use Symfony\Component\Finder\Finder;

/*
 * `{{ }}` HTML-escapes, and the browser decodes those entities again before
 * running an inline handler attribute as JavaScript. Interpolating data
 * into a quoted JS string inside onsubmit/onclick/x-on therefore breaks on
 * a value like O'Brien (the confirmation silently disappears and the form
 * submits) and lets a crafted value run script. Build the string in PHP and
 * pass it through @js() instead: confirm(@js('Delete ' . $name . '?')).
 */
it('never interpolates Blade echoes into a confirm() string literal', function () {
    $finder = Finder::create()
        ->files()
        ->name('*.blade.php')
        ->in([resource_path('views'), base_path('modules')]);

    $offenders = [];
    foreach ($finder as $file) {
        foreach (explode("\n", $file->getContents()) as $i => $line) {
            if (preg_match('/confirm\(\s*([\'"`])(?:(?!\1).)*\{[{!]/', $line) === 1) {
                $offenders[] = str_replace(base_path().'/', '', $file->getPathname()).':'.($i + 1);
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('renders a confirmation that survives an apostrophe in the name', function () {
    $html = Blade::render(
        '<form onsubmit="return confirm(@js(\'Delete \' . $name . \'?\'))"></form>',
        ['name' => "O'Brien\"); alert(1); //"],
    );

    preg_match('/onsubmit="([^"]*)"/', $html, $m);
    $js = html_entity_decode($m[1], ENT_QUOTES);

    // The decoded handler is one string literal with no way out of it.
    expect($js)->toStartWith("return confirm('")
        ->and($js)->toEndWith("')")
        ->and(substr_count($js, "'"))->toBe(2);
});
