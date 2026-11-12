<?php

namespace App\Services\Uptime;

/**
 * A write target for an HTTP response body that keeps only the first N bytes
 * and silently drops the rest.
 *
 * The uptime prober walks the whole fleet in one process. The HTTP client
 * normally buffers a complete response body in memory, so a single site
 * that streams an enormous (or endless) body could exhaust memory and stop
 * every later probe in the run. Aborting the transfer instead is not an
 * option: that surfaces as a transport error, and a site with a merely
 * large homepage would then be reported down.
 *
 * It is a PHP stream wrapper rather than a stream object because the HTTP
 * client's `sink` option only re-opens (and so truncates) a sink between
 * redirect hops when the sink is a path; a shared stream would end up with
 * every hop's body concatenated. Each open gets its own buffer, held by the
 * open handle, so nothing has to be cleaned up afterwards.
 *
 * Every write reports the full length as written. Reporting less makes the
 * transfer fail with a write error.
 */
final class CappedBodySink
{
    public const SCHEME = 'cwcapped';

    /** @var resource|null Set by PHP when a stream context is passed. */
    public $context;

    private string $buffer = '';

    private int $cap = 1;

    private int $position = 0;

    /**
     * The path to pass as the HTTP client's `sink` option.
     */
    public static function path(int $maxBytes): string
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        return self::SCHEME.'://sink/'.max(1, $maxBytes);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->cap = max(1, (int) basename($path));
        $this->buffer = '';
        $this->position = 0;

        return true;
    }

    public function stream_write(string $data): int
    {
        $room = $this->cap - strlen($this->buffer);
        if ($room > 0) {
            $this->buffer .= substr($data, 0, $room);
        }

        return strlen($data);
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->buffer, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->buffer);
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->buffer) + $offset,
            default => -1,
        };

        if ($target < 0) {
            return false;
        }

        $this->position = min($target, strlen($this->buffer));

        return true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['mode' => 0100600, 'size' => strlen($this->buffer)];
    }

    /**
     * The HTTP client refuses a sink path whose parent directory does not
     * exist, so everything under this scheme reports as an existing
     * directory.
     *
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 040700, 'size' => 0];
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        $this->buffer = '';
    }
}
