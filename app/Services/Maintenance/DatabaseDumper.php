<?php

namespace App\Services\Maintenance;

use RuntimeException;

/**
 * Streams a gzipped mysqldump of Control's own database to the output
 * buffer (the response body), without a shell and without the password on
 * any command line: mysqldump is started from an argv array and gets the
 * password through MYSQL_PWD in its own environment, which other local
 * users cannot read (unlike /proc/<pid>/cmdline). Compression happens in
 * PHP, so no `| gzip` pipeline is needed.
 */
class DatabaseDumper
{
    /**
     * @param  array<string, mixed>  $cfg  a config('database.connections.*') entry
     * @return array{argv: list<string>, env: array<string, string>}
     */
    public function command(array $cfg): array
    {
        $env = ['PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin')];
        $pwd = (string) ($cfg['password'] ?? '');
        if ($pwd !== '') {
            $env['MYSQL_PWD'] = $pwd;
        }

        return [
            'argv' => [
                'mysqldump',
                '--user='.(string) ($cfg['username'] ?? 'root'),
                '--host='.(string) ($cfg['host'] ?? '127.0.0.1'),
                '--port='.(string) ($cfg['port'] ?? '3306'),
                '--single-transaction',
                '--quick',
                '--no-tablespaces',
                '--',
                (string) ($cfg['database'] ?? 'clockwork'),
            ],
            'env' => $env,
        ];
    }

    /**
     * @param  array<string, mixed>  $cfg
     */
    public function streamGzipped(array $cfg): void
    {
        ['argv' => $argv, 'env' => $env] = $this->command($cfg);

        $proc = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (! is_resource($proc)) {
            throw new RuntimeException('Could not start mysqldump.');
        }

        $gz = deflate_init(ZLIB_ENCODING_GZIP);
        if ($gz === false) {
            throw new RuntimeException('Could not initialise gzip compression.');
        }

        while (! feof($pipes[1])) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk === false) {
                break;
            }
            if ($chunk !== '') {
                echo deflate_add($gz, $chunk, ZLIB_NO_FLUSH);
                flush();
            }
        }
        echo deflate_add($gz, '', ZLIB_FINISH);

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
}
