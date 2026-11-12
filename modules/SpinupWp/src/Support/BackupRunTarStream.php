<?php

namespace Modules\SpinupWp\Support;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read-only stream that presents several source streams as one uncompressed
 * tar archive, produced on the fly.
 *
 * A SpinupWP backup run is two bucket objects (database dump + files
 * tarball) while the backup relay archives exactly one stream per run. This
 * wraps both members into a single tar so one archive object holds the whole
 * run, without spooling multi-gigabyte backups to local disk. Sources are
 * opened lazily, one at a time, in order.
 *
 * Each member's byte length must be known up front (tar headers precede the
 * data). A source that delivers fewer or more bytes than declared aborts the
 * read with an exception rather than producing a silently corrupt archive.
 */
final class BackupRunTarStream
{
    public const PROTOCOL = 'clockwork-backup-run-tar';

    private const BLOCK = 512;

    /** @var resource|null Set by PHP when the wrapper is opened. */
    public $context;

    /**
     * Member lists handed from open() to stream_open(), keyed by token.
     *
     * @var array<string, list<array{name: string, size: int, mtime: int, open: Closure}>>
     */
    private static array $pending = [];

    /** @var list<array{name: string, size: int, mtime: int, open: Closure}> */
    private array $members = [];

    private int $index = -1;

    /** Literal bytes (header, padding, trailer) waiting to be read. */
    private string $buffer = '';

    /** @var resource|null */
    private $source = null;

    private int $sourceRemaining = 0;

    private bool $finished = false;

    private int $position = 0;

    private int $totalSize = 0;

    /**
     * Each member's `open` returns a readable stream positioned at its first byte.
     *
     * @param  list<array{name: string, size: int, mtime?: int|null, open: Closure}>  $members
     * @return resource
     */
    public static function open(array $members)
    {
        if ($members === []) {
            throw new InvalidArgumentException('A tar stream needs at least one member.');
        }

        $normalised = [];
        foreach ($members as $member) {
            if ($member['size'] < 0) {
                throw new InvalidArgumentException("Negative size for tar member {$member['name']}.");
            }
            $normalised[] = [
                'name' => $member['name'],
                'size' => $member['size'],
                'mtime' => (int) ($member['mtime'] ?? time()),
                'open' => $member['open'],
            ];
        }

        if (! in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        $token = bin2hex(random_bytes(8));
        self::$pending[$token] = $normalised;

        $stream = fopen(self::PROTOCOL.'://'.$token, 'r');
        if ($stream === false) {
            unset(self::$pending[$token]);
            throw new RuntimeException('Could not open the backup tar stream.');
        }

        return $stream;
    }

    /**
     * Exact byte length of the archive for the given members.
     *
     * @param  list<array{name: string, size: int, mtime?: int|null, open: Closure}>  $members
     */
    public static function archiveSize(array $members): int
    {
        $total = 2 * self::BLOCK; // end-of-archive marker
        foreach ($members as $member) {
            $total += self::BLOCK + $member['size'] + self::padding($member['size']);
        }

        return $total;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $token = (string) parse_url($path, PHP_URL_HOST);
        if (! isset(self::$pending[$token]) || ! str_starts_with($mode, 'r')) {
            return false;
        }

        $this->members = self::$pending[$token];
        unset(self::$pending[$token]);
        $this->totalSize = self::archiveSize($this->members);

        return true;
    }

    public function stream_read(int $count): string
    {
        $out = '';

        while ($count > 0 && ($this->buffer !== '' || ! $this->finished)) {
            if ($this->buffer !== '') {
                $chunk = substr($this->buffer, 0, $count);
                $this->buffer = (string) substr($this->buffer, strlen($chunk));
                $out .= $chunk;
                $count -= strlen($chunk);

                continue;
            }

            if ($this->source !== null) {
                if ($this->sourceRemaining === 0) {
                    $this->closeSource();

                    continue;
                }

                $chunk = fread($this->source, min($count, $this->sourceRemaining));
                if ($chunk === false || ($chunk === '' && feof($this->source))) {
                    $name = $this->members[$this->index]['name'];
                    throw new RuntimeException("Backup member {$name} ended {$this->sourceRemaining} bytes short of its listed size.");
                }
                $this->sourceRemaining -= strlen($chunk);
                $out .= $chunk;
                $count -= strlen($chunk);

                // Hand back what we have rather than blocking on a slow source.
                if ($out !== '') {
                    break;
                }

                continue;
            }

            $this->advance();
        }

        $this->position += strlen($out);

        return $out;
    }

    public function stream_eof(): bool
    {
        return $this->finished && $this->buffer === '';
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => $this->totalSize, 'mode' => 0100444];
    }

    public function stream_close(): void
    {
        if (is_resource($this->source)) {
            fclose($this->source);
        }
        $this->source = null;
    }

    /** Move to the next member (header + data), or emit the trailer. */
    private function advance(): void
    {
        $this->index++;

        if (! isset($this->members[$this->index])) {
            $this->buffer = str_repeat("\0", 2 * self::BLOCK);
            $this->finished = true;

            return;
        }

        $member = $this->members[$this->index];
        $source = ($member['open'])();
        if (! is_resource($source)) {
            throw new RuntimeException("Could not open backup member {$member['name']}.");
        }

        $this->buffer = self::header($member['name'], $member['size'], $member['mtime']);
        $this->source = $source;
        $this->sourceRemaining = $member['size'];
    }

    private function closeSource(): void
    {
        $member = $this->members[$this->index];

        if (is_resource($this->source)) {
            $extra = fread($this->source, 1);
            fclose($this->source);
            if (is_string($extra) && $extra !== '') {
                $this->source = null;
                throw new RuntimeException("Backup member {$member['name']} is larger than its listed size.");
            }
        }
        $this->source = null;
        $this->buffer = str_repeat("\0", self::padding($member['size']));
    }

    private static function padding(int $size): int
    {
        return (self::BLOCK - ($size % self::BLOCK)) % self::BLOCK;
    }

    /** One 512-byte ustar header block for a regular file. */
    private static function header(string $name, int $size, int $mtime): string
    {
        $name = ltrim(str_replace('\\', '/', $name), '/');
        if ($name === '' || strlen($name) > 100) {
            throw new InvalidArgumentException("Tar member name must be 1-100 bytes: {$name}");
        }

        // Sizes of 8 GiB and above do not fit the 11-digit octal field; use
        // the GNU base-256 form (high bit set, big-endian binary).
        $sizeField = $size < 0o100000000000
            ? sprintf('%011o', $size)."\0"
            : "\x80".str_pad(ltrim(pack('J', $size), "\0"), 11, "\0", STR_PAD_LEFT);

        $header = str_pad($name, 100, "\0")
            ."0000644\0"
            ."0000000\0"
            ."0000000\0"
            .$sizeField
            .sprintf('%011o', max(0, $mtime))."\0"
            .'        '                 // checksum placeholder
            .'0'                        // regular file
            .str_repeat("\0", 100)      // link name
            ."ustar\0".'00'
            .str_repeat("\0", 32)       // owner name
            .str_repeat("\0", 32)       // group name
            .str_repeat("\0", 8)        // device major
            .str_repeat("\0", 8)        // device minor
            .str_repeat("\0", 155);     // prefix
        $header = str_pad($header, self::BLOCK, "\0");

        $checksum = array_sum(array_map('ord', str_split($header)));

        return substr_replace($header, sprintf('%06o', $checksum)."\0 ", 148, 8);
    }
}
