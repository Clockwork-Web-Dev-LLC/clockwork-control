<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Services\Ssh\SshClient;
use RuntimeException;

class SiteMySqlClient
{
    public function __construct(private readonly SshClient $ssh) {}

    /**
     * Run a SQL query on the site's MySQL database, returning rows as associative arrays.
     *
     * Credentials are sent through a temporary defaults file on the remote server so the
     * password is never visible in `ps -e` and never appears on the command line.
     *
     * @return array<int, array<string, string>>
     */
    public function query(Site $site, string $sql): array
    {
        $output = $this->rawQuery($site, $sql);

        return $this->parseTabular($output);
    }

    /**
     * Run a query that returns no rows (or that we don't care to parse).
     */
    public function execute(Site $site, string $sql): string
    {
        return $this->rawQuery($site, $sql);
    }

    /**
     * Probe whether MySQL is reachable with the stored credentials.
     *
     * @return array{ok: bool, message: string, version?: string}
     */
    public function ping(Site $site): array
    {
        try {
            $rows = $this->query($site, 'SELECT VERSION() AS v');
            $version = $rows[0]['v'] ?? null;

            return [
                'ok' => true,
                'message' => "Connected to MySQL {$version}.",
                'version' => $version,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array<int, string>
     */
    public function listTables(Site $site, ?string $likePrefix = null): array
    {
        $sql = 'SHOW TABLES';
        if ($likePrefix !== null) {
            // Defense-in-depth: reject anything that doesn't look like a valid MySQL
            // identifier prefix before interpolation. Callers pass operator-controlled
            // table_prefix values (extracted from wp-config.php), which are generally
            // safe but are not guaranteed quote-free. SHOW TABLES is read-only so the
            // worst-case attack is read-amplification, but tightening costs nothing.
            if (! preg_match('/^[a-zA-Z0-9_]+$/', $likePrefix)) {
                throw new RuntimeException(
                    'Invalid table prefix for SHOW TABLES LIKE: must match [a-zA-Z0-9_]+. Got: '.substr($likePrefix, 0, 32)
                );
            }
            // SHOW TABLES LIKE expects underscores escaped.
            $escaped = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $likePrefix);
            $sql .= sprintf(" LIKE '%s%%'", $escaped);
        }
        $rows = $this->query($site, $sql);

        return array_map(fn (array $r) => array_values($r)[0] ?? '', $rows);
    }

    private function rawQuery(Site $site, string $sql): string
    {
        $this->guardCredentials($site);

        $dbHost = $site->db_host ?: 'localhost';
        $dbPort = (int) ($site->db_port ?: 3306);

        $quoteIni = static fn (string $val): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $val).'"';

        $defaults = sprintf(
            "[client]\nuser=%s\npassword=%s\nhost=%s\nport=%d\n",
            $quoteIni((string) $site->db_user),
            $quoteIni((string) $site->db_password),
            $quoteIni($dbHost),
            $dbPort,
        );

        // The defaults file travels on the remote shell's stdin, never in the
        // command string (sshd runs that as `sh -c "<string>"`, readable by
        // any local user in /proc/<pid>/cmdline while it runs). The remote
        // script:
        //  1. writes stdin to a 600-mode tempfile (umask before mktemp)
        //  2. runs mysql --defaults-file=$TMP --disable-local-infile -B -e "$SQL" -- "$DB"
        //  3. removes the tempfile (trap covers errors)
        // -B = batch (TSV) output, NULLs become "NULL".
        // The sentinel carries mysql's exit status, so any failure ("command
        // not found", an unknown option, a lost connection) is an error rather
        // than output to be parsed as a header row. It is only printed once
        // the setup steps have succeeded; no sentinel means failure too.
        $sentinel = '__CLOCKWORK_MYSQL_EXIT__';
        $remoteScript = sprintf(
            'set -e; umask 077; TMP=$(mktemp); trap \'rm -f "$TMP"\' EXIT; '
            .'cat > "$TMP"; set +e; '
            .'mysql --defaults-file="$TMP" --disable-local-infile -B -e %s -- %s 2>&1; '
            .'echo "%s:$?"',
            escapeshellarg($sql),
            escapeshellarg((string) $site->db_name),
            $sentinel,
        );

        $raw = $this->ssh->execWithStdin($site->server, $remoteScript, $defaults);

        $exit = null;
        $output = $raw;
        if (preg_match('/(?:^|\n)'.$sentinel.':(\d+)\s*$/', $raw, $m, PREG_OFFSET_CAPTURE)) {
            $exit = (int) $m[1][0];
            $output = substr($raw, 0, $m[0][1]);
        }

        // The CLI prints "ERROR ..." to stderr, which we've merged via 2>&1.
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with(ltrim($line), 'ERROR')) {
                throw new RuntimeException("MySQL error on {$site->domain}: ".trim($line));
            }
        }

        if ($exit !== 0) {
            $detail = trim($output) !== '' ? trim(strtok(trim($output), "\n")) : 'no output';
            throw new RuntimeException(
                "MySQL query failed on {$site->domain} (".($exit === null ? 'no exit status' : "exit {$exit}")."): {$detail}"
            );
        }

        return $output;
    }

    private function guardCredentials(Site $site): void
    {
        if (! $site->db_name || ! $site->db_user || ! $site->db_password) {
            throw new RuntimeException(
                "Site {$site->domain} is missing DB credentials. Run clockwork:extract-wp-configs first."
            );
        }

        foreach (['db_name' => $site->db_name, 'db_user' => $site->db_user, 'db_password' => $site->db_password, 'db_host' => $site->db_host ?? ''] as $field => $val) {
            if (preg_match('/[\r\n\0]/', (string) $val)) {
                throw new RuntimeException("Site {$site->domain} has invalid control characters in {$field}.");
            }
        }

        if (str_starts_with((string) $site->db_name, '-')) {
            throw new RuntimeException("Site {$site->domain} has invalid db_name starting with '-'.");
        }

        $dbHost = (string) ($site->db_host ?: 'localhost');
        if (
            $dbHost !== 'localhost'
            && filter_var($dbHost, FILTER_VALIDATE_IP) === false
            // `_` is not valid in DNS hostnames but is common in container
            // and /etc/hosts names, and worked before this check existed.
            && ! preg_match('/^[a-z0-9_](?:[a-z0-9_.-]{0,251}[a-z0-9_])?$/i', $dbHost)
        ) {
            throw new RuntimeException("Site {$site->domain} has an invalid db_host.");
        }
    }

    /**
     * Parse mysql -B (tab-separated) output into associative rows.
     *
     * @return array<int, array<string, string>>
     */
    private function parseTabular(string $output): array
    {
        $lines = preg_split('/\r?\n/', trim($output)) ?: [];
        if (count($lines) < 1 || $lines[0] === '') {
            return [];
        }

        $headers = explode("\t", array_shift($lines));
        $rows = [];

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $values = explode("\t", $line);
            $row = [];
            foreach ($headers as $i => $h) {
                $v = $values[$i] ?? '';
                $row[$h] = $v === 'NULL' ? null : $v;
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
