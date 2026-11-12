<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\Site;
use App\Services\Ssh\SshClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Find (and with --delete, remove) the wp-config.php backups that older
 * versions of WpConfigConstantInjector left next to wp-config.php:
 * `wp-config.php.clockwork-bak`, a plain copy of the file (database
 * credentials and salts) that kept the original's mode, often 0644, and
 * that a web server serves as text when it sits in the docroot. Also picks
 * up `.wp-config.php.clockwork-bak.*` should a write ever have been cut off
 * before it could clean up.
 *
 * Looks only in each site's WordPress directory and the directory above it,
 * matches only regular files with exactly those names, and lists before it
 * deletes. Dry run by default. Not scheduled: run it once after upgrading.
 */
class RemoveWpConfigBackups extends Command
{
    protected $signature = 'clockwork:remove-wp-config-backups
        {--delete : Actually delete the files found (default: list only)}
        {--server= : Limit to one server (id or name)}';

    protected $description = 'Find and remove wp-config.php.clockwork-bak copies left by older versions (dry run unless --delete).';

    public function handle(SshClient $ssh): int
    {
        $delete = (bool) $this->option('delete');

        $servers = Server::query()
            ->where('is_ignored', false)
            ->when($this->option('server'), function ($q, $filter) {
                ctype_digit((string) $filter) ? $q->whereKey((int) $filter) : $q->where('name', $filter);
            })
            ->orderBy('name')
            ->get();

        $found = 0;
        $failed = 0;

        foreach ($servers as $server) {
            $dirs = [];
            foreach (Site::query()->where('server_id', $server->id)->get() as $site) {
                $wpPath = $site->resolveWpPath();
                if ($wpPath === null || $wpPath === '' || ! str_starts_with($wpPath, '/')) {
                    continue;
                }
                $wpPath = rtrim($wpPath, '/');
                $dirs[$wpPath] = true;
                $dirs[dirname($wpPath)] = true;
            }
            if ($dirs === []) {
                continue;
            }

            try {
                $output = $ssh->execPrivileged($server, $this->buildScript(array_keys($dirs), $delete), 300);
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$server->name}: {$e->getMessage()}");

                continue;
            }

            foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
                if (str_starts_with($line, 'FOUND ')) {
                    $found++;
                    $this->line("{$server->name}: ".($delete ? 'deleted ' : 'found ').substr($line, 6));
                } elseif (str_starts_with($line, 'ERROR ')) {
                    $failed++;
                    $this->error("{$server->name}: ".substr($line, 6));
                }
            }
        }

        $this->info(sprintf(
            '%s %d backup file%s%s.',
            $delete ? 'Deleted' : 'Found',
            $found,
            $found === 1 ? '' : 's',
            $delete || $found === 0 ? '' : ' (dry run; re-run with --delete to remove them)',
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string>  $dirs
     */
    private function buildScript(array $dirs, bool $delete): string
    {
        $list = implode(' ', array_map('escapeshellarg', $dirs));
        $action = $delete ? '-print -delete' : '-print';

        // sudo -S prints a bare newline after reading the password; with
        // stderr folded into the output that empty line must not count as
        // an error.
        return <<<SH
if sudo -n true 2>/dev/null; then
    do_sudo() { sudo "\$@"; }
else
    do_sudo() { printf '%s\\n' "\$CW_SUDO_PW" | sudo -S -p '' "\$@"; }
fi
for d in {$list}; do
    [ -d "\$d" ] || continue
    do_sudo find "\$d" -maxdepth 1 -type f \\( -name 'wp-config.php.clockwork-bak' -o -name '.wp-config.php.clockwork-bak.*' \\) {$action} 2>&1 \\
        | while IFS= read -r line; do
            case "\$line" in /*) echo "FOUND \$line" ;; '') ;; *) echo "ERROR \$line" ;; esac
        done
done
SH;
    }
}
