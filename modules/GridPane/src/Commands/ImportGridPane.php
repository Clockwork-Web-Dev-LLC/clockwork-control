<?php

namespace Modules\GridPane\Commands;

use App\Models\Server;
use App\Models\Site;
use App\Models\SiteIngestExclusion;
use App\Support\SiteIngestExclusionSet;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\GridPane\GridPaneClient;

#[Signature('clockwork:import-gridpane {--dry-run : Simulate the import without writing any changes to the database}')]
#[Description('Import (or refresh) servers and sites from the GridPane API. Cross-references servers by IP or GridPane server ID. Idempotent.')]
class ImportGridPane extends Command
{
    public function handle(GridPaneClient $gridpane): int
    {
        if (! $gridpane->isConfigured()) {
            $this->error('GRIDPANE_API_KEY is not configured in .env or Settings.');

            return self::FAILURE;
        }

        if ($gridpane->isViewOnly()) {
            $this->comment('Running in View-Only Mode: Remote mutations, WP-CLI executions, and Companion deployments are strictly disabled.');
        }

        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->warn('DRY RUN: Database changes will be rolled back.');
        }

        $this->info('Fetching GridPane servers…');
        try {
            $gpServers = $gridpane->servers();
        } catch (\Throwable $e) {
            $this->error('Failed fetching servers from GridPane: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line('  '.count($gpServers).' servers found');
        if ($gridpane->wasPartial()) {
            $this->warn('  Server list may be incomplete: GridPane stopped responding partway through pagination. Re-run this command shortly to pick up the rest.');
        }

        $this->info('Fetching GridPane sites…');
        try {
            $gpSites = $gridpane->sites();
        } catch (\Throwable $e) {
            $this->error('Failed fetching sites from GridPane: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line('  '.count($gpSites).' sites found');
        if ($gridpane->wasPartial()) {
            $this->warn('  Site list may be incomplete: GridPane stopped responding partway through pagination. Re-run this command shortly to pick up the rest.');
        }

        // Site rows never carry a system_user/user string directly — only
        // system_user_id, a foreign key into /system-user. Fetch the fleet's
        // system users once up front and resolve site_user by id below,
        // rather than per-site API calls.
        $this->info('Fetching GridPane system users…');
        try {
            $gpSystemUsers = $gridpane->systemUsers();
        } catch (\Throwable $e) {
            $this->error('Failed fetching system users from GridPane: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line('  '.count($gpSystemUsers).' system users found');
        if ($gridpane->wasPartial()) {
            $this->warn('  System user list may be incomplete: GridPane stopped responding partway through pagination. Re-run this command shortly to pick up the rest.');
        }
        $systemUsernameById = [];
        foreach ($gpSystemUsers as $u) {
            if (isset($u['id'], $u['username']) && is_string($u['username']) && $u['username'] !== '') {
                $systemUsernameById[(string) $u['id']] = $u['username'];
            }
        }

        $serverStats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'linked_existing' => 0, 'skipped_no_ip' => 0];
        $siteStats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'adopted' => 0, 'skipped_no_domain' => 0, 'skipped_other_host' => 0, 'skipped_excluded' => 0];

        try {
            DB::transaction(function () use ($gpServers, $gpSites, $systemUsernameById, &$serverStats, &$siteStats, $dryRun) {
                $serverIdByGpId = [];
                $exclusions = SiteIngestExclusion::compile();

                foreach ($gpServers as $row) {
                    $server = $this->upsertServer($row, $serverStats);
                    if ($server && isset($row['id'])) {
                        $serverIdByGpId[(string) $row['id']] = $server->id;
                    }
                }

                foreach ($gpSites as $row) {
                    $this->upsertSite($row, $serverIdByGpId, $systemUsernameById, $siteStats, $exclusions);
                }

                if ($dryRun) {
                    throw new \RuntimeException('DRY_RUN_ROLLBACK');
                }
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'DRY_RUN_ROLLBACK') {
                throw $e;
            }
        }

        $this->newLine();
        $prefix = $dryRun ? '[DRY RUN] ' : '';
        $this->info($prefix.'Servers: '.json_encode($serverStats));
        $this->info($prefix.'Sites:   '.json_encode($siteStats));

        return self::SUCCESS;
    }

    /**
     * Host-id columns of every other hosting integration. A site row carrying
     * one of these is tracked by that host and is never taken over here.
     */
    private const OTHER_HOST_ID_COLUMNS = [
        'spinupwp_id',
        'pressable_site_id',
        'wpengine_install_name',
        'kinsta_environment_id',
        'cloudways_app_id',
        'turnkeywp_site_id',
    ];

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $stats
     */
    protected function upsertServer(array $row, array &$stats): ?Server
    {
        $gpId = isset($row['id']) ? (string) $row['id'] : '';
        if ($gpId === '') {
            return null;
        }

        // A server without a usable IP (still provisioning, or a malformed
        // row) is skipped until a later run: a placeholder hostname would
        // point SSH at the Control host itself.
        $ip = $row['ip'] ?? $row['server_ip'] ?? null;
        $ip = is_string($ip) ? trim($ip) : '';
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $stats['skipped_no_ip']++;
            $this->warn("  Skipping GridPane server {$gpId}: no valid IP address yet.");

            return null;
        }

        $name = (string) ($row['label'] ?? $row['name'] ?? "gridpane-server-{$gpId}");

        /** @var ?Server $server */
        $server = Server::where('gridpane_server_id', $gpId)->first();
        if (! $server) {
            // Adopt an existing row for the same box (added by hand, or
            // imported from another panel or cloud). Only the GridPane link is
            // added; its SSH settings and cloud provider link stay as they are.
            $existing = Server::where('hostname', $ip)->where('ssh_port', 22)->first()
                ?? Server::where('hostname', $ip)->first();
            if ($existing) {
                $existing->gridpane_server_id = $gpId;
                $existing->save();
                $stats['linked_existing']++;

                return $existing;
            }
        }

        if (! $server) {
            $server = new Server([
                'name' => $name,
                'hostname' => $ip,
                'ssh_port' => 22,
                'ssh_user' => 'root',
                // Marks the box as GridPane-managed for the UI. provider_id is
                // left for clockwork:reconcile-provider to fill with the real
                // cloud instance id.
                'provider' => Server::PROVIDER_GRIDPANE,
                'status' => Server::STATUS_UNKNOWN,
            ]);
            $server->gridpane_server_id = $gpId;
            $server->save();
            $stats['created']++;

            return $server;
        }

        $server->fill(['name' => $name, 'hostname' => $ip]);
        if ($server->isDirty()) {
            $server->save();
            $stats['updated']++;
        } else {
            $stats['unchanged']++;
        }

        return $server;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $serverIdByGpId
     * @param  array<string, string>  $systemUsernameById
     * @param  array<string, int>  $stats
     */
    protected function upsertSite(array $row, array $serverIdByGpId, array $systemUsernameById, array &$stats, SiteIngestExclusionSet $exclusions): ?Site
    {
        $domain = $row['url'] ?? $row['domain'] ?? $row['primary_domain'] ?? null;
        if (! $domain) {
            $stats['skipped_no_domain']++;

            return null;
        }

        // Clean domain format (e.g. remove https:// or trailing slashes)
        $domain = (string) preg_replace('#^https?://#', '', rtrim(strtolower((string) $domain), '/'));

        $gpSiteId = isset($row['id']) ? (string) $row['id'] : null;
        $gpServerId = isset($row['server_id']) ? (string) $row['server_id'] : null;
        $serverId = $gpServerId ? ($serverIdByGpId[$gpServerId] ?? null) : null;

        if ($exclusions->blocks(Site::HOSTING_PROVIDER_GRIDPANE, $gpSiteId, $domain)) {
            $this->warn("  Skipping {$domain}: dropped from Clockwork ingest — not re-importing.");
            $stats['skipped_excluded']++;

            return null;
        }

        /** @var ?Site $site */
        $site = null;
        if ($gpSiteId) {
            $site = Site::withoutGlobalScopes()->where('gridpane_site_id', $gpSiteId)->first();
        }

        $adopting = false;
        if (! $site) {
            $site = Site::withoutGlobalScopes()->where('domain', $domain)->first();

            if ($site) {
                $owner = $this->otherHostOwner($site);
                if ($owner !== null) {
                    $this->line("  Skipping {$domain}: still tracked by {$owner}; not moving it to GridPane.");
                    $stats['skipped_other_host']++;

                    return null;
                }
                $adopting = true;
            }
        }

        // GridPane's site payloads never carry a literal system_user/user
        // string (kept here only in case a future API version adds one) —
        // in practice this always resolves via system_user_id against the
        // system-users map built in handle(). A site whose id can't be
        // resolved (e.g. the owning user was deleted from GridPane) falls
        // back to the 'gridpane' placeholder only when creating a brand-new
        // site record; an existing site keeps whatever site_user it already
        // has rather than being clobbered back to the placeholder on every
        // re-import.
        $gpSystemUserId = isset($row['system_user_id']) ? (string) $row['system_user_id'] : null;
        $systemUser = $row['system_user'] ?? $row['user'] ?? ($gpSystemUserId !== null ? ($systemUsernameById[$gpSystemUserId] ?? null) : null);
        if ($systemUser === null && ! $site) {
            $systemUser = 'gridpane';
        }

        $attributes = [
            'domain' => $domain,
            'hosting_provider' => Site::HOSTING_PROVIDER_GRIDPANE,
            'gridpane_site_id' => $gpSiteId,
        ];

        // Path, WordPress flag and certificate source are set when the row is
        // created or taken over; after that an operator's correction (WordPress
        // in a subdirectory, a cert managed elsewhere) sticks.
        if (! $site || $adopting || empty($site->wp_path)) {
            $attributes['wp_path'] = "/var/www/{$domain}/htdocs";
        }
        if (! $site || $adopting) {
            $attributes['is_wordpress'] = true;
            if (! in_array($site?->cert_source, [Site::CERT_SOURCE_EXTERNAL, Site::CERT_SOURCE_REDIRECT_ONLY], true)) {
                $attributes['cert_source'] = Site::CERT_SOURCE_EXTERNAL;
            }
        }

        if ($serverId) {
            $attributes['server_id'] = $serverId;
        }

        if ($systemUser !== null) {
            $attributes['site_user'] = $systemUser;
        }

        if (! $site) {
            $site = Site::create($attributes);
            $stats['created']++;

            return $site;
        }

        $site->fill($attributes);
        if ($site->isDirty()) {
            $site->save();
            $stats[$adopting ? 'adopted' : 'updated']++;
        } else {
            $stats['unchanged']++;
        }

        return $site;
    }

    /**
     * Which other host still tracks this row, or null. An active row whose
     * hosting_provider is another host (a custom / standalone site, say) also
     * counts, so a matching domain on GridPane never silently re-homes it.
     * Archived rows that are not ingest-excluded may be taken over.
     */
    private function otherHostOwner(Site $site): ?string
    {
        foreach (self::OTHER_HOST_ID_COLUMNS as $column) {
            if (! empty($site->{$column})) {
                return $site->hostLabel()." ({$column} {$site->{$column}})";
            }
        }

        if ($site->archived_at === null
            && $site->hosting_provider !== null
            && $site->hosting_provider !== Site::HOSTING_PROVIDER_GRIDPANE) {
            return $site->hostLabel();
        }

        return null;
    }
}
