<?php

use App\Services\Uptime\CappedBodySink;
use GuzzleHttp\Psr7\LazyOpenStream;

/*
| The uptime prober hands CappedBodySink::path() to the HTTP client as its
| `sink`. Guzzle's curl handler checks the path's directory exists, wraps it
| in a LazyOpenStream('w+'), writes each chunk curl delivers, then rewinds
| and reads it as the response body — the same steps as below.
*/

it('keeps only the first N bytes of a streamed body and accepts the rest without error', function () {
    $path = CappedBodySink::path(65536);
    expect(is_dir(dirname($path)))->toBeTrue();

    $stream = new LazyOpenStream($path, 'w+');
    $chunk = str_repeat('a', 16384);
    for ($i = 0; $i < 64; $i++) {
        // curl treats a short write as an error, so every write must report its full length.
        expect($stream->write($chunk))->toBe(16384);
    }

    $stream->rewind();
    $body = $stream->getContents();

    expect(strlen($body))->toBe(65536)
        ->and($stream->getSize())->toBe(65536);
});

it('gives each open (each redirect hop) its own buffer', function () {
    $path = CappedBodySink::path(65536);

    $first = new LazyOpenStream($path, 'w+');
    $first->write('<html>first hop</html>');
    $second = new LazyOpenStream($path, 'w+');
    $second->write('<html>final page</html>');

    $second->rewind();
    expect($second->getContents())->toBe('<html>final page</html>');
});
