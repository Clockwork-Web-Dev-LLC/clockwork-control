<?php

namespace Modules\AiRemedy\Services;

use App\Models\Server;
use App\Services\Ssh\SshClient;
use Throwable;

class ServerTelemetryCollector
{
    public function __construct(protected SshClient $ssh) {}

    /**
     * Gather a comprehensive read-only diagnostic bundle from the target server over SSH.
     *
     * @return array{
     *     ok: bool,
     *     server_id: int,
     *     hostname: string,
     *     uptime?: string,
     *     loadavg?: array{0: float, 1: float, 2: float},
     *     cores?: int,
     *     memory?: array<string, mixed>,
     *     disk?: array<string, mixed>,
     *     top_cpu?: array<int, array<string, string>>,
     *     top_mem?: array<int, array<string, string>>,
     *     services?: array<string, string>,
     *     recent_errors?: string,
     *     raw_output?: string,
     *     error?: string
     * }
     */
    public function collect(Server $server): array
    {
        try {
            $session = $this->ssh->connect($server);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'server_id' => $server->id,
                'hostname' => $server->hostname,
                'error' => 'SSH connection failed: '.$e->getMessage(),
            ];
        }

        $session->setTimeout(12);

        $script = $this->buildDiagnosticScript();

        try {
            $raw = (string) $session->exec("bash -c '{$script}' 2>&1");
        } catch (Throwable $e) {
            $session->disconnect();

            return [
                'ok' => false,
                'server_id' => $server->id,
                'hostname' => $server->hostname,
                'error' => 'SSH exec failed: '.$e->getMessage(),
            ];
        }

        $session->disconnect();

        return $this->parseOutput($server, $raw);
    }

    protected function buildDiagnosticScript(): string
    {
        return <<<'BASH'
echo "===UPTIME==="
uptime 2>/dev/null

echo "===CORES==="
nproc 2>/dev/null || echo 1

echo "===FREE==="
free -m 2>/dev/null

echo "===DF==="
df -h / 2>/dev/null

echo "===TOP_CPU==="
ps aux --sort=-%cpu 2>/dev/null | head -n 12

echo "===TOP_MEM==="
ps aux --sort=-%mem 2>/dev/null | head -n 12

echo "===SERVICES==="
for svc in nginx php8.5-fpm php8.4-fpm php8.3-fpm php8.2-fpm php8.1-fpm mysql mariadb redis-server fail2ban; do
    if systemctl list-unit-files "$svc.service" &>/dev/null; then
        st=$(systemctl is-active "$svc" 2>/dev/null)
        echo "$svc:$st"
    fi
done

echo "===NGINX_ERR==="
if [ -f /var/log/nginx/error.log ]; then
    tail -n 25 /var/log/nginx/error.log 2>/dev/null
fi

echo "===END==="
BASH;
    }

    /**
     * @return array{
     *     ok: bool,
     *     server_id: int,
     *     hostname: string,
     *     uptime?: string,
     *     loadavg?: array{0: float, 1: float, 2: float},
     *     cores?: int,
     *     memory?: array<string, mixed>,
     *     disk?: array<string, mixed>,
     *     top_cpu?: array<int, array<string, string>>,
     *     top_mem?: array<int, array<string, string>>,
     *     services?: array<string, string>,
     *     recent_errors?: string,
     *     raw_output?: string,
     *     error?: string
     * }
     */
    protected function parseOutput(Server $server, string $raw): array
    {
        // Logs and process arguments can carry invalid UTF-8, which would make
        // the JSON-cast run columns and the LLM prompt fail to encode.
        $raw = mb_scrub($raw, 'UTF-8');

        $sections = [];
        $current = null;

        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (preg_match('/^===([A-Z_]+)===$/', $line, $m)) {
                $current = $m[1];
                $sections[$current] = '';

                continue;
            }
            if ($current !== null) {
                $sections[$current] .= $line."\n";
            }
        }

        $uptimeStr = trim($sections['UPTIME'] ?? '');
        $loadavg = null;
        if (preg_match('/load average:\s*([0-9.]+),\s*([0-9.]+),\s*([0-9.]+)/i', $uptimeStr, $m)) {
            $loadavg = [(float) $m[1], (float) $m[2], (float) $m[3]];
        }

        $cores = (int) trim($sections['CORES'] ?? '1');
        if ($cores < 1) {
            $cores = 1;
        }

        // Parse Memory (free -m)
        $memData = [];
        $freeRaw = trim($sections['FREE'] ?? '');
        foreach (explode("\n", $freeRaw) as $fLine) {
            if (str_starts_with($fLine, 'Mem:')) {
                $parts = preg_split('/\s+/', $fLine) ?: [];
                if (count($parts) >= 7) {
                    $total = (int) $parts[1];
                    $used = (int) $parts[2];
                    $avail = (int) $parts[6];
                    $pct = $total > 0 ? round(($used / $total) * 100, 1) : 0;
                    $memData = [
                        'total_mb' => $total,
                        'used_mb' => $used,
                        'available_mb' => $avail,
                        'used_percent' => $pct,
                    ];
                }
            }
        }

        // Parse Disk (df -h /)
        $diskData = [];
        $dfRaw = trim($sections['DF'] ?? '');
        $dfLines = explode("\n", $dfRaw);
        if (count($dfLines) >= 2) {
            $dfParts = preg_split('/\s+/', $dfLines[1]) ?: [];
            if (count($dfParts) >= 5) {
                $diskData = [
                    'size' => $dfParts[1],
                    'used' => $dfParts[2],
                    'available' => $dfParts[3],
                    'use_pct' => $dfParts[4],
                ];
            }
        }

        // Parse Top CPU & Memory Processes
        $topCpu = $this->parsePs(trim($sections['TOP_CPU'] ?? ''));
        $topMem = $this->parsePs(trim($sections['TOP_MEM'] ?? ''));

        // Parse Services
        $services = [];
        foreach (explode("\n", trim($sections['SERVICES'] ?? '')) as $sLine) {
            if (str_contains($sLine, ':')) {
                [$svc, $st] = explode(':', $sLine, 2);
                $services[trim($svc)] = trim($st);
            }
        }

        $recentErrors = $this->sanitizeOutput(trim($sections['NGINX_ERR'] ?? ''));

        return [
            'ok' => true,
            'server_id' => $server->id,
            'hostname' => $server->hostname,
            'uptime' => $uptimeStr,
            'loadavg' => $loadavg,
            'cores' => $cores,
            'memory' => $memData,
            'disk' => $diskData,
            'top_cpu' => $topCpu,
            'top_mem' => $topMem,
            'services' => $services,
            'recent_errors' => $recentErrors !== '' ? mb_strimwidth($recentErrors, 0, 1500, '…') : null,
            // Redact first: truncating first can split a secret so the
            // redaction patterns no longer recognise what is left of it.
            'raw_output' => mb_strimwidth($this->sanitizeOutput($raw), 0, 4000, '…'),
        ];
    }

    /**
     * Sanitize sensitive credentials and tokens from diagnostic strings before logging or sending to LLM.
     */
    public function sanitizeOutput(string $text): string
    {
        // Redact bearer tokens
        $text = (string) preg_replace('/(bearer\s+)[a-zA-Z0-9_\-\.]{8,}/i', '$1[REDACTED_TOKEN]', $text);

        // Redact CLI passwords e.g. -pMySecretPass or -p"MySecretPass" without mangling long flags like --path=...
        $text = (string) preg_replace('/(?<=^|\s)-p["\']?[^\s"\'&]+["\']?/i', '-p[REDACTED_PASSWORD]', $text);

        // Redact query string / env key patterns (password=..., secret=..., api_key=...)
        $text = (string) preg_replace('/((?:password|passwd|secret|token|api_key|app_key|auth)=)[^\s&]+/i', '$1[REDACTED]', $text);

        // Redact long CLI flags carrying a secret, with = or a space:
        // --password S3cret, --dbpass=..., --user_pass=..., --api-key ...
        $text = (string) preg_replace('/(?<=^|\s)(--?[\w-]*(?:pass|pwd|secret|token|api[_-]?key)[\w-]*)(=|\s+)(?!\[REDACTED)[^\s&]+/im', '$1$2[REDACTED]', $text);

        // Redact environment assignments such as MYSQL_PWD=..., CW_SUDO_PW=..., DB_PASSWORD=...
        $text = (string) preg_replace('/\b([A-Za-z0-9_]*(?:PASS|PWD|PW|SECRET|TOKEN|API_KEY|APP_KEY)[A-Za-z0-9_]*=)(?!\[REDACTED)[^\s&]+/i', '$1[REDACTED]', $text);

        // mysql/mariadb/sshpass also take the password as a separate -p argument.
        $text = (string) preg_replace_callback('/^.*\b(?:mysql\w*|mariadb\w*|sshpass)\b.*$/im', fn (array $m) => (string) preg_replace('/(?<=^|\s)-p\s+\S+/', '-p [REDACTED_PASSWORD]', $m[0]), $text);

        // HTTP basic credentials: curl -u user:pass, Authorization headers, user:pass@host URLs
        $text = (string) preg_replace('/(?<=^|\s)(-u|--user)(\s+|=)([^\s:]+):\S+/m', '$1$2$3:[REDACTED]', $text);
        $text = (string) preg_replace('/(authorization:\s*(?:basic|digest|token)\s+)\S+/i', '$1[REDACTED]', $text);
        $text = (string) preg_replace('/([a-z][a-z0-9+.-]*:\/\/[^\/\s:@]+:)[^@\s\/]+@/i', '$1[REDACTED]@', $text);

        // WordPress password-reset and similar one-time keys in URLs (?action=rp&key=...)
        $text = (string) preg_replace('/([?&](?:key|rp_key|reset_key|nonce)=)[^\s&"\']+/i', '$1[REDACTED]', $text);

        // Redact OpenRouter / OpenAI / Anthropic API keys (sk-or-..., sk-...)
        $text = (string) preg_replace('/sk-(?:or-)?[a-zA-Z0-9_\-]{16,}/i', '[REDACTED_API_KEY]', $text);

        // Redact PEM private key blocks (RSA, OPENSSH, EC, DSA, PGP)
        $text = (string) preg_replace('/-----BEGIN [A-Z0-9 ]+PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]+PRIVATE KEY-----/i', '[REDACTED_PRIVATE_KEY]', $text);

        return $text;
    }

    /**
     * @return array<int, array<string, string>>
     */
    protected function parsePs(string $psOutput): array
    {
        $lines = explode("\n", $psOutput);
        $results = [];

        // Skip header line
        for ($i = 1; $i < count($lines); $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }
            $cols = preg_split('/\s+/', $line, 11) ?: [];
            if (count($cols) >= 11) {
                $results[] = [
                    'user' => $cols[0],
                    'pid' => $cols[1],
                    'cpu_pct' => $cols[2],
                    'mem_pct' => $cols[3],
                    'command' => $this->sanitizeOutput($cols[10]),
                ];
            }
        }

        return array_slice($results, 0, 8);
    }
}
