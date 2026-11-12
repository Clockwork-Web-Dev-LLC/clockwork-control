<?php

namespace Tests\Feature\Companion;

use App\Models\Site;
use App\Services\Companion\ClockworkCompanionClient;
use App\Support\SsrfGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| When a Companion request is sent more than once
|--------------------------------------------------------------------------
|
| Most Companion POSTs change the site (install a plugin, run a snippet,
| start a backup). Sending one twice does the work twice, so a request is
| only repeated when the first attempt provably never reached the handler.
*/

function repeatTestSite(): Site
{
    return Site::factory()->create([
        'domain' => 'repeat-site.example',
        'companion_installed' => true,
        'companion_secret' => 'test-secret',
    ]);
}

/**
 * @param  callable(Request): mixed  $responder
 * @return \ArrayObject<int, string> every URL requested
 */
function recordCompanionRequests(callable $responder): \ArrayObject
{
    $urls = new \ArrayObject;
    Http::fake(function (Request $request) use ($responder, $urls) {
        $urls->append($request->url());

        return $responder($request);
    });

    return $urls;
}

describe('a 2xx that is not labelled JSON', function () {
    it('uses JSON recovered from the body instead of sending the request again', function () {
        $urls = recordCompanionRequests(fn () => Http::response(
            '<script>tz()</script>{"ok":true,"output":"ran once"}',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8'],
        ));

        $result = (new ClockworkCompanionClient(repeatTestSite()))->executeCodeSnippet('echo 1;');

        expect($result['output'])->toBe('ran once');
        expect($urls->count())->toBe(1);
    });

    it('still retries via ?rest_route= when the answer is an HTML page (the REST handler never ran)', function () {
        $urls = recordCompanionRequests(fn (Request $request) => str_contains($request->url(), 'rest_route=')
            ? Http::response(['ok' => true, 'output' => 'via rest_route'], 200)
            : Http::response('<!doctype html><html><body>Welcome</body></html>', 200, ['Content-Type' => 'text/html']));

        $result = (new ClockworkCompanionClient(repeatTestSite()))->executeCodeSnippet('echo 1;');

        expect($result['output'])->toBe('via rest_route');
        expect($urls->count())->toBe(2);
    });

    it('does not resend a mutating request whose body is neither our JSON nor an HTML page', function () {
        $urls = recordCompanionRequests(fn () => Http::response('', 200, ['Content-Type' => 'text/plain']));

        expect(fn () => (new ClockworkCompanionClient(repeatTestSite()))->createBackup())
            ->toThrow(\RuntimeException::class, 'non-JSON');
        expect($urls->count())->toBe(1);
    });

    it('does not resend DELETE /debug-log when the JSON is recoverable', function () {
        $urls = recordCompanionRequests(fn () => Http::response('notice{"ok":true}', 200, ['Content-Type' => 'text/html']));

        (new ClockworkCompanionClient(repeatTestSite()))->clearDebugLog();

        expect($urls->count())->toBe(1);
    });
});

describe('retries', function () {
    it('does not resend a mutating POST after an HTTP error', function () {
        $urls = recordCompanionRequests(fn () => Http::response(['code' => 'install_failed'], 500));

        expect(fn () => (new ClockworkCompanionClient(repeatTestSite()))->installPlugin('sample'))->toThrow(\Exception::class);
        expect($urls->count())->toBe(1);
    });

    it('does not resend a mutating POST after a timeout', function () {
        $urls = recordCompanionRequests(function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds');
        });

        expect(fn () => (new ClockworkCompanionClient(repeatTestSite()))->togglePlugin('sample/sample.php', 'activate'))
            ->toThrow(ConnectionException::class);
        expect($urls->count())->toBe(1);
    });

    it('resends a mutating POST, re-signed, when the connection was refused', function () {
        $signatures = [];
        $lastSignatureHeader = [];
        $attempt = 0;
        Http::fake(function (Request $request) use (&$attempt, &$signatures, &$lastSignatureHeader) {
            $signatures[] = $request->header('X-Clockwork-Timestamp')[0];
            $lastSignatureHeader = $request->header('X-Clockwork-Signature');
            if (++$attempt === 1) {
                throw new ConnectionException('cURL error 7: Failed to connect to repeat-site.example port 443: Connection refused');
            }

            return Http::response(['ok' => true, 'moderated' => 1], 200);
        });

        (new ClockworkCompanionClient(repeatTestSite()))->moderateComments([1], 'spam');

        expect($attempt)->toBe(2);
        expect($signatures[0])->not->toBe($signatures[1]);
        expect($lastSignatureHeader)->toHaveCount(1);
    });

    it('still retries a GET after an HTTP error', function () {
        $urls = recordCompanionRequests(fn () => Http::response(['code' => 'busy'], 503));

        expect(fn () => (new ClockworkCompanionClient(repeatTestSite()))->health())->toThrow(\Exception::class);
        expect($urls->count())->toBe(2);
    });
});

describe('documented non-2xx outcomes', function () {
    it('reports a pinned secret as ok:false secret_pinned instead of throwing', function () {
        Http::fake(['*' => Http::response(['code' => 'secret_pinned', 'message' => 'pinned'], 409)]);

        $result = (new ClockworkCompanionClient(repeatTestSite()))->rotateSecret();

        expect($result)->toBe(['ok' => false, 'error_code' => 'secret_pinned', 'error' => 'pinned']);
    });

    it('reports a missing malware-scan route as http_404 so the caller can fall back to SSH', function () {
        Http::fake(['*' => Http::response(['code' => 'rest_no_route', 'message' => 'No route was found.'], 404)]);

        $result = (new ClockworkCompanionClient(repeatTestSite()))->malwareScan();

        expect($result['ok'])->toBeFalse()->and($result['error_code'])->toBe('http_404');
    });

    it('still throws for a malware-scan server error', function () {
        Http::fake(['*' => Http::response('boom', 500)]);

        expect(fn () => (new ClockworkCompanionClient(repeatTestSite()))->malwareScan())
            ->toThrow(\RuntimeException::class, 'HTTP 500');
    });
});

describe('address pinning', function () {
    it('connects a signed request to the address the SSRF check validated', function () {
        SsrfGuard::fake(['repeat-site.example' => ['9.9.9.9']]);
        $seen = new \ArrayObject;
        Http::globalMiddleware(fn (callable $handler) => function ($request, array $options) use ($handler, $seen) {
            $seen->append($options['curl'][CURLOPT_RESOLVE] ?? null);

            return $handler($request, $options);
        });
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        (new ClockworkCompanionClient(repeatTestSite()))->health();

        expect($seen->getArrayCopy())->toBe([['repeat-site.example:443:9.9.9.9']]);
    });
});
