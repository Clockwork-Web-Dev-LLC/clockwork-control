<?php

use App\Models\Site;
use App\Services\Logs\NginxLogParser;

/*
| $remote_user comes from the client's Basic auth header and may contain
| spaces. Such lines used to be dropped silently, so the request never
| reached ThreatLog or Exploit Shield.
*/

it('parses lines whose remote_user contains spaces or brackets', function () {
    $site = Site::factory()->create();
    $lines = implode("\n", [
        '198.51.100.30 - - [11/Nov/2026:10:00:00 +0000] "GET / HTTP/1.1" 200 512 "-" "Mozilla/5.0"',
        '198.51.100.31 - Jane Doe [11/Nov/2026:10:00:01 +0000] "GET /.env HTTP/1.1" 404 0 "-" "curl/8.0"',
        '198.51.100.32 - a [b] c [11/Nov/2026:10:00:02 +0000] "POST /wp-login.php HTTP/1.1" 302 0 "-" "x"',
    ]);

    $rows = app(NginxLogParser::class)->parse($lines, $site);

    expect($rows)->toHaveCount(3)
        ->and($rows[1]['ip'])->toBe('198.51.100.31')
        ->and($rows[1]['request_path'])->toBe('/.env')
        ->and($rows[1]['status_code'])->toBe(404)
        ->and($rows[2]['request_method'])->toBe('POST');
});
