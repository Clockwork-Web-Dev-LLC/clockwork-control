<?php

namespace App\Models;

use App\Jobs\CaptureSiteScreenshotJob;
use App\Services\HostingProvider\HostingProviderRegistry;
use App\Services\Screenshots\SiteScreenshotService;
use App\Services\Updates\ObservedUpdateRecorder;
use App\Services\Uptime\UptimeStatsCalculator;
use App\Support\Monitoring\DomainIgnoreList;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\BillCom\BillComCustomer;
use Modules\ClientManagement\Models\Client;
use Modules\Core\Contracts\HostingProvider;
use Modules\Core\ModuleStateResolver;

/**
 * @property int $id
 * @property ?int $spinupwp_id
 * @property ?string $pressable_site_id
 * @property ?string $wpengine_install_name
 * @property ?string $kinsta_environment_id
 * @property ?string $cloudways_app_id
 * @property ?string $gridpane_site_id
 * @property ?string $turnkeywp_site_id
 * @property ?int $server_id null for Pressable-hosted sites — Pressable has no server concept
 * @property string $hosting_provider spinupwp|pressable
 * @property string $domain
 * @property ?string $notes
 * @property ?string $screenshot_path
 * @property ?Carbon $screenshot_captured_at
 * @property ?array $dashboard_layout
 * @property ?array $settings_layout
 * @property ?string $site_user
 * @property ?string $wp_path
 * @property ?string $db_host
 * @property ?int $db_port
 * @property ?string $db_name
 * @property ?string $db_user
 * @property ?string $db_password encrypted at rest
 * @property ?string $table_prefix
 * @property ?string $nginx_access_log_path
 * @property bool $is_wordpress
 * @property bool $is_multisite
 * @property bool $wordfence_enabled
 * @property bool $llar_enabled
 * @property ?bool $wp_core_update
 * @property ?bool $wp_theme_updates
 * @property ?bool $wp_plugin_updates
 * @property ?Carbon $wp_updates_checked_at
 * @property ?Carbon $wp_plugins_detected_at
 * @property ?string $cert_source none|spinupwp_le|external|redirect_only
 * @property ?Carbon $cert_expires_at
 * @property ?Carbon $cert_renews_at
 * @property ?string $cert_notes
 * @property ?string $cert_state none|green|yellow|red
 * @property ?Carbon $cert_state_changed_at
 * @property ?string $cloudflare_state unknown|proxied|dns_only|not_using
 * @property ?Carbon $cloudflare_checked_at
 * @property ?string $resolved_a_record
 * @property ?string $resolved_ns_record
 * @property ?Carbon $archived_at
 * @property ?int $consolidated_into_site_id
 * @property bool $is_inactive
 * @property ?string $inactive_reason
 * @property bool $companion_installed
 * @property ?string $companion_variant companion|renegade
 * @property ?string $companion_version
 * @property ?array $companion_capabilities
 * @property ?string $companion_secret encrypted at rest
 * @property bool $companion_tls_verify validate this site's TLS certificate on Companion calls
 * @property ?Carbon $companion_last_seen_at
 * @property ?array $companion_snapshot
 * @property ?Carbon $companion_snapshot_at
 * @property ?Carbon $companion_stuck_since
 * @property ?string $companion_stuck_reason
 * @property ?Carbon $login_protection_lost_at set while Gatekeeper is meant to run here but nothing limits logins; see withLostLoginProtection()
 * @property ?string $contact_form_plugin
 * @property bool $contact_form_test_enabled
 * @property ?Carbon $contact_form_test_subscribed_at
 * @property ?Carbon $contact_form_test_unsubscribed_at
 * @property ?string $client_email
 * @property ?int $client_id
 * @property bool $care_plan_enabled
 * @property bool $backup_relay_enabled
 * @property ?string $backup_relay_frequency daily|twice_weekly|weekly; null inherits the global setting
 * @property ?Carbon $backup_relay_last_archived_at
 * @property ?int $backup_relay_last_size_bytes
 * @property ?string $backup_relay_last_sha256
 * @property ?array $backup_relay_last_manifest
 * @property ?Carbon $backup_relay_last_attempt_at last archive attempt (success or failure)
 * @property ?string $backup_relay_last_error last failed attempt's error; null once an archive succeeds
 * @property ?Carbon $backup_relay_failing_since first failure in the current unbroken failure streak
 * @property ?string $bill_com_customer_id
 * @property ?string $bill_com_customer_name
 * @property ?string $bill_com_linked_via_invoice
 * @property ?Carbon $bill_com_linked_at
 * @property ?bool $care_plan_override
 * @property bool $auto_updates_paused
 * @property ?string $auto_updates_paused_reason short note shown as a tooltip in the fleet listing
 * @property ?Carbon $auto_updates_last_run_at last time the nightly loop touched this site
 * @property bool $uptime_monitoring_enabled
 * @property string $uptime_state up|down|maintenance|probe_blocked|unknown
 * @property ?Carbon $uptime_last_checked_at
 * @property ?Carbon $uptime_last_up_at
 * @property ?int $uptime_last_status_code
 * @property int $uptime_consecutive_failures
 * @property ?Carbon $uptime_down_since
 * @property ?Carbon $uptime_maintenance_since
 * @property ?Carbon $uptime_probe_blocked_since start of the current unbroken run of HTTP 429 probe answers
 * @property int $uptime_consecutive_blocked HTTP 429 answers in a row (the run probe_blocked waits for)
 * @property ?Carbon $uptime_probe_blocked_alerted_at when ops was told about that run (one notice per run)
 * @property ?Carbon $uptime_ignored_at
 * @property ?string $uptime_ignore_reason
 * @property bool $uptime_sla_exempt
 * @property ?string $uptime_exemption_reason
 * @property ?string $uptime_require_keyword
 * @property bool $uptime_skip_body_check
 * @property ?Carbon $sucuri_unavailable_at
 * @property ?string $sucuri_unavailable_reason
 * @property ?Carbon $psi_unavailable_at
 * @property ?string $psi_unavailable_reason
 * @property ?Carbon $resource_metrics_cursor_at
 * @property ?string $contact_form_test_form_id
 * @property ?string $contact_form_test_url
 * @property ?string $contact_form_test_state success|failed|pending
 * @property ?Carbon $contact_form_test_state_changed_at
 * @property ?Carbon $contact_form_last_test_at
 * @property ?string $contact_form_last_test_error
 * @property int $contact_form_test_failure_streak
 * @property ?Carbon $contact_forms_detected_at
 * @property ?array $gatekeeper_settings
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read ?Server $server
 * @property-read ?Client $client
 * @property-read Collection<int, ThreatLog> $threatLogs
 * @property-read Collection<int, NginxLogCursor> $nginxLogCursors
 * @property-read Collection<int, BlockedIp> $blockedIps
 * @property-read Collection<int, ContactFormTestRun> $contactFormTestRuns
 * @property-read Collection<int, SiteSecurityScan> $securityScans
 * @property-read ?SiteSecurityScan $latestSiteCheckScan
 * @property-read ?SiteSecurityScan $latestChecksumScan
 * @property-read Collection<int, SiteIngestExclusion> $ingestExclusions
 *
 * @method static Builder<Site> notArchived()
 * @method static Builder<Site> backupRelayEnabled()
 * @method static Builder<Site> gatekeeperProtected()
 * @method static Builder<Site> loginUnprotected()
 * @method static Builder<Site> carePlanEligible()
 * @method static Builder<Site> hostMonitored()
 * @method static Builder<Site> notDomainIgnored()
 * @method static Builder<Site> stuckInMaintenance()
 */
class Site extends Model
{
    use HasFactory;

    public const HOSTING_PROVIDER_SPINUPWP = 'spinupwp';

    public const HOSTING_PROVIDER_PRESSABLE = 'pressable';

    public const HOSTING_PROVIDER_WPENGINE = 'wpengine';

    public const HOSTING_PROVIDER_KINSTA = 'kinsta';

    public const HOSTING_PROVIDER_CLOUDWAYS = 'cloudways';

    public const HOSTING_PROVIDER_GRIDPANE = 'gridpane';

    public const HOSTING_PROVIDER_TURNKEYWP = 'turnkeywp';

    public const HOSTING_PROVIDER_CUSTOM = 'custom';

    /**
     * Hosting providers with no server concept at all — server_id is
     * always null, so any host-agnostic query gating on "is this site's
     * hosting eligible for X" must treat these as always-eligible rather
     * than requiring a Server row that will never exist. See
     * scopeHostMonitored() below for the real consumer.
     */
    private const HOSTING_PROVIDERS_WITHOUT_SERVER = [
        self::HOSTING_PROVIDER_PRESSABLE,
        self::HOSTING_PROVIDER_WPENGINE,
        self::HOSTING_PROVIDER_KINSTA,
        self::HOSTING_PROVIDER_CUSTOM,
    ];

    /** Daily scheduler slot for `clockwork:backup-relay-run` (app timezone). */
    public const BACKUP_RELAY_SCHEDULE_HOUR = 4;

    public const BACKUP_RELAY_SCHEDULE_MINUTE = 58;

    /** @var list<string> */
    public const BACKUP_RELAY_FREQUENCIES = ['daily', 'twice_weekly', 'weekly'];

    public const CERT_SOURCE_NONE = 'none';

    public const CERT_SOURCE_SPINUPWP_LE = 'spinupwp_le';

    public const CERT_SOURCE_EXTERNAL = 'external';

    // Redirect-only domains (or parked domains, or sites behind CF Flexible SSL) where the
    // origin cert is intentionally ignored. Skipped by SSL state monitoring.
    public const CERT_SOURCE_REDIRECT_ONLY = 'redirect_only';

    // Cert data obtained via a direct TLS handshake (LiveCertProbe) rather than a
    // hosting provider's API — used for any site with no spinupwp_id (Pressable
    // today; any future non-SpinupWP provider automatically gets this too).
    public const CERT_SOURCE_LIVE_PROBE = 'live_probe';

    public const SSL_STATE_NONE = 'none';

    public const SSL_STATE_GREEN = 'green';

    public const SSL_STATE_YELLOW = 'yellow';

    public const SSL_STATE_RED = 'red';

    public const DOMAIN_EXPIRATION_STATE_NONE = 'none';

    public const DOMAIN_EXPIRATION_STATE_GREEN = 'green';

    public const DOMAIN_EXPIRATION_STATE_YELLOW = 'yellow';

    public const DOMAIN_EXPIRATION_STATE_RED = 'red';

    public const CF_UNKNOWN = 'unknown';

    public const CF_PROXIED = 'proxied';

    public const CF_DNS_ONLY = 'dns_only';

    public const CF_NOT_USING = 'not_using';

    public const CONTACT_FORM_PLUGIN_CF7 = 'contact-form-7';

    public const CONTACT_FORM_PLUGIN_WPFORMS = 'wpforms';

    public const CONTACT_FORM_PLUGIN_GRAVITY = 'gravityforms';

    public const FORM_TEST_STATE_PENDING = 'pending';

    public const FORM_TEST_STATE_SUCCESS = 'success';

    public const FORM_TEST_STATE_FAILED = 'failed';

    public const UPTIME_STATE_UP = 'up';

    public const UPTIME_STATE_DOWN = 'down';

    public const UPTIME_STATE_MAINTENANCE = 'maintenance';

    /** Abandoned-window nag: maintenance longer than this is an Issue. */
    public const UPTIME_STUCK_MAINTENANCE_HOURS = 2;

    public const UPTIME_STATE_UNKNOWN = 'unknown';

    /**
     * The site rate-limits the probe (HTTP 429), so we can't tell whether it
     * is up. Not an outage: it never counts as downtime.
     */
    public const UPTIME_STATE_PROBE_BLOCKED = 'probe_blocked';

    protected $fillable = [
        'spinupwp_id',
        'pressable_site_id',
        'wpengine_install_name',
        'kinsta_environment_id',
        'cloudways_app_id',
        'gridpane_site_id',
        'turnkeywp_site_id',
        'server_id',
        'hosting_provider',
        'domain',
        'notes',
        'screenshot_path',
        'screenshot_captured_at',
        'dashboard_layout',
        'settings_layout',
        'site_user',
        'wp_path',
        'db_host',
        'db_port',
        'db_name',
        'db_user',
        'db_password',
        'table_prefix',
        'nginx_access_log_path',
        'is_wordpress',
        'is_multisite',
        'wordfence_enabled',
        'llar_enabled',
        'wp_core_update',
        'wp_theme_updates',
        'wp_plugin_updates',
        'wp_updates_checked_at',
        'wp_plugins_detected_at',
        'cert_source',
        'cert_expires_at',
        'cert_renews_at',
        'cert_notes',
        'cert_state',
        'cert_state_changed_at',
        'cloudflare_state',
        'cloudflare_checked_at',
        'resolved_a_record',
        'resolved_ns_record',
        'archived_at',
        'consolidated_into_site_id',
        'is_inactive',
        'inactive_reason',
        'companion_installed',
        'companion_variant',
        'gatekeeper_settings',
        'companion_version',
        'companion_capabilities',
        'companion_secret',
        'companion_tls_verify',
        'companion_last_seen_at',
        'companion_snapshot',
        'companion_snapshot_at',
        'companion_stuck_since',
        'companion_stuck_reason',
        'login_protection_lost_at',
        'companion_finding_state',
        'contact_form_plugin',
        'detected_forms',
        'contact_form_test_enabled',
        'contact_form_test_subscribed_at',
        'contact_form_test_unsubscribed_at',
        'client_email',
        'care_plan_enabled',
        'backup_relay_enabled',
        'backup_relay_frequency',
        'backup_relay_last_archived_at',
        'backup_relay_last_size_bytes',
        'backup_relay_last_sha256',
        'backup_relay_last_manifest',
        'backup_relay_last_attempt_at',
        'backup_relay_last_error',
        'backup_relay_failing_since',
        'bill_com_customer_id',
        'bill_com_customer_name',
        'bill_com_linked_via_invoice',
        'bill_com_linked_at',
        'care_plan_override',
        'auto_updates_paused',
        'auto_updates_paused_reason',
        'auto_updates_last_run_at',
        'uptime_monitoring_enabled',
        'uptime_state',
        'uptime_last_checked_at',
        'uptime_last_up_at',
        'uptime_last_status_code',
        'uptime_consecutive_failures',
        'uptime_down_since',
        'uptime_maintenance_since',
        'uptime_probe_blocked_since',
        'uptime_probe_blocked_alerted_at',
        'uptime_consecutive_blocked',
        'uptime_ignored_at',
        'uptime_ignore_reason',
        'uptime_sla_exempt',
        'uptime_exemption_reason',
        'uptime_require_keyword',
        'uptime_skip_body_check',
        'sucuri_unavailable_at',
        'sucuri_unavailable_reason',
        'psi_unavailable_at',
        'psi_unavailable_reason',
        'resource_metrics_cursor_at',
        'contact_form_test_form_id',
        'contact_form_test_url',
        'contact_form_test_state',
        'contact_form_test_state_changed_at',
        'contact_form_last_test_at',
        'contact_form_last_test_error',
        'contact_form_test_failure_streak',
        'contact_forms_detected_at',
        'domain_expires_at',
        'domain_registrar',
        'domain_rdap_status',
        'domain_rdap_checked_at',
        'domain_rdap_error',
        'domain_expiration_state',
        'domain_expiration_state_changed_at',
        'seo_indexable',
        'seo_blocked_reason',
        'seo_checked_at',
        'seo_blocked_snippet',
        'seo_monitoring_enabled',
        'seo_state_changed_at',
        'seo_meta_snippet',
        'seo_header_snippet',
        'seo_robots_snippet',
    ];

    protected $hidden = [
        'db_password',
        'companion_secret',
    ];

    protected function casts(): array
    {
        return [
            'db_port' => 'integer',
            'db_password' => 'encrypted',
            'is_wordpress' => 'boolean',
            'is_multisite' => 'boolean',
            'wordfence_enabled' => 'boolean',
            'llar_enabled' => 'boolean',
            'wp_core_update' => 'boolean',
            'wp_theme_updates' => 'boolean',
            'wp_plugin_updates' => 'boolean',
            'wp_updates_checked_at' => 'datetime',
            'wp_plugins_detected_at' => 'datetime',
            'cert_expires_at' => 'datetime',
            'cert_renews_at' => 'datetime',
            'cert_state_changed_at' => 'datetime',
            'cloudflare_checked_at' => 'datetime',
            'archived_at' => 'datetime',
            'is_inactive' => 'boolean',
            'screenshot_captured_at' => 'datetime',
            'companion_installed' => 'boolean',
            'companion_capabilities' => 'array',
            'gatekeeper_settings' => 'array',
            'companion_secret' => 'encrypted',
            'companion_tls_verify' => 'boolean',
            'dashboard_layout' => 'array',
            'settings_layout' => 'array',
            'domain_expires_at' => 'datetime',
            'domain_rdap_checked_at' => 'datetime',
            'domain_expiration_state_changed_at' => 'datetime',
            'seo_indexable' => 'boolean',
            'seo_checked_at' => 'datetime',
            'seo_monitoring_enabled' => 'boolean',
            'seo_state_changed_at' => 'datetime',
            'companion_last_seen_at' => 'datetime',
            'companion_snapshot' => 'array',
            'companion_snapshot_at' => 'datetime',
            'companion_stuck_since' => 'datetime',
            'login_protection_lost_at' => 'datetime',
            'companion_finding_state' => 'array',
            'detected_forms' => 'array',
            'contact_forms_detected_at' => 'datetime',
            'care_plan_enabled' => 'boolean',
            'backup_relay_enabled' => 'boolean',
            'backup_relay_last_archived_at' => 'datetime',
            'backup_relay_last_size_bytes' => 'integer',
            'backup_relay_last_manifest' => 'array',
            'backup_relay_last_attempt_at' => 'datetime',
            'backup_relay_failing_since' => 'datetime',
            'bill_com_linked_at' => 'datetime',
            'care_plan_override' => 'boolean',
            'auto_updates_paused' => 'boolean',
            'auto_updates_last_run_at' => 'datetime',
            'uptime_monitoring_enabled' => 'boolean',
            'uptime_last_checked_at' => 'datetime',
            'uptime_last_up_at' => 'datetime',
            'uptime_last_status_code' => 'integer',
            'uptime_consecutive_failures' => 'integer',
            'uptime_down_since' => 'datetime',
            'uptime_maintenance_since' => 'datetime',
            'uptime_probe_blocked_since' => 'datetime',
            'uptime_consecutive_blocked' => 'integer',
            'uptime_probe_blocked_alerted_at' => 'datetime',
            'uptime_ignored_at' => 'datetime',
            'uptime_sla_exempt' => 'boolean',
            'uptime_skip_body_check' => 'boolean',
            'sucuri_unavailable_at' => 'datetime',
            'psi_unavailable_at' => 'datetime',
            'resource_metrics_cursor_at' => 'datetime',
            'contact_form_test_enabled' => 'boolean',
            'contact_form_test_subscribed_at' => 'datetime',
            'contact_form_test_unsubscribed_at' => 'datetime',
            'contact_form_test_state_changed_at' => 'datetime',
            'contact_form_last_test_at' => 'datetime',
            'contact_form_test_failure_streak' => 'integer',
        ];
    }

    /**
     * Number of plugin updates pending per the cached Companion snapshot.
     * Returns 0 when no snapshot, no plugins key, or the field is missing —
     * older snapshots and Companion < 1.14 may lack it.
     */
    public function getPluginUpdatesAvailableAttribute(): int
    {
        return (int) ($this->companion_snapshot['plugins']['counts']['updates_available'] ?? 0);
    }

    /**
     * Number of theme updates pending. Companion v1.15.0+ surfaces
     * snapshot.themes.counts.updates_available; older versions return 0.
     */
    public function getThemeUpdatesAvailableAttribute(): int
    {
        return (int) ($this->companion_snapshot['themes']['counts']['updates_available'] ?? 0);
    }

    /**
     * True iff WP core has an update available. Companion v1.15.0+ surfaces
     * snapshot.wp_core.update_available; older versions return false.
     */
    public function getCoreUpdateAvailableAttribute(): bool
    {
        return (bool) ($this->companion_snapshot['wp_core']['update_available'] ?? false);
    }

    /**
     * True iff the pending core update is a major-version bump (e.g. 6 → 7).
     * Used to gate the Updates page's confirm dialog.
     */
    public function getCoreUpdateIsMajorAttribute(): bool
    {
        $isMinor = $this->companion_snapshot['wp_core']['is_minor_update'] ?? null;

        return $this->core_update_available && $isMinor === false;
    }

    /**
     * Count of pending translation updates. Companion v1.15.0+; older 0.
     */
    public function getTranslationUpdatesCountAttribute(): int
    {
        return (int) ($this->companion_snapshot['translations']['count'] ?? 0);
    }

    /**
     * Archived sites are excluded from polling, dashboards, and ingest
     * pipelines via this scope. Use Site::query() for the default 'active'
     * set; chain ->withoutGlobalScope('notArchived') (or
     * ->withoutGlobalScopes()) when you genuinely need archived rows
     * (importer dedupe, orphan finder).
     */
    protected static function booted(): void
    {
        static::addGlobalScope('notArchived', function (Builder $query) {
            $query->whereNull("{$query->getModel()->getTable()}.archived_at");
        });

        static::created(function (Site $site) {
            if (! app()->runningUnitTests()) {
                CaptureSiteScreenshotJob::dispatch($site->id);
            }
        });

        // A Companion snapshot that reports a WordPress core proves the site
        // runs WordPress. Heal is_wordpress here rather than in each place
        // that writes a snapshot, so a site enrolled without the flag doesn't
        // stay out of the WordPress-only jobs (core checksums, lockout and
        // firewall pulls) forever. Never clears the flag.
        static::saving(function (Site $site) {
            if (! $site->is_wordpress && isset($site->companion_snapshot['wp_core'])) {
                $site->is_wordpress = true;
            }
        });

        // Updates applied by something other than Control (WordPress
        // auto-updates, another updater, wp-admin) only show up as version
        // changes between two snapshots. Compared here, where the previous
        // snapshot is still the original, rather than in each place that
        // writes one. Informational rows only; never throws.
        static::updated(function (Site $site) {
            if ($site->wasChanged('companion_snapshot')) {
                app(ObservedUpdateRecorder::class)->recordSnapshotChange($site);
            }
        });
    }

    public function scopeNotArchived(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function scopeBackupRelayEnabled(Builder $query): Builder
    {
        return $query->where('backup_relay_enabled', true);
    }

    /**
     * Fleet-wide Gatekeeper default from /settings/gatekeeper. Resolved once
     * per request — the WordPress Plugins page calls gatekeeperEnabled() on
     * every row and must not hit app_settings 200 times.
     */
    public static function fleetGatekeeperEnabled(): bool
    {
        try {
            return (bool) app(Settings::class)->get('gatekeeper.enabled', false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Is Gatekeeper the effective login-lockout layer on this site?
     *
     * Mirrors GatekeeperSettingsPusher::buildPayload(): the plugin must
     * advertise the capability, and either the per-site override says
     * enabled or (no override) the fleet default does. This is the
     * "protected" test that replaces `llar_enabled` as the fleet moves off
     * Limit Login Attempts Reloaded — Weird Stats, the WordPress Plugins
     * page, and the LLAR installer all key off it.
     */
    public function gatekeeperEnabled(): bool
    {
        if (! $this->companion_installed) {
            return false;
        }

        $caps = is_array($this->companion_capabilities) ? $this->companion_capabilities : [];
        if (! in_array('gatekeeper', $caps, true)) {
            return false;
        }

        $override = is_array($this->gatekeeper_settings) ? $this->gatekeeper_settings : [];
        if (array_key_exists('enabled', $override) && $override['enabled'] !== '' && $override['enabled'] !== null) {
            return (bool) $override['enabled'];
        }

        return self::fleetGatekeeperEnabled();
    }

    /**
     * SQL twin of gatekeeperEnabled(). Per-site `enabled` is always written
     * as a JSON boolean (SitesController::updateGatekeeperSettings), so the
     * JSON-path comparison is safe on both MySQL and the sqlite test DB.
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeGatekeeperProtected(Builder $query): Builder
    {
        $fleetEnabled = self::fleetGatekeeperEnabled();

        return $query
            ->where('companion_installed', true)
            ->whereJsonContains('companion_capabilities', 'gatekeeper')
            ->where(function (Builder $q) use ($fleetEnabled) {
                $q->where('gatekeeper_settings->enabled', true);

                if ($fleetEnabled) {
                    // Inheriting sites: no override row, or an override that
                    // doesn't pin `enabled` either way.
                    $q->orWhereNull('gatekeeper_settings')
                        ->orWhereNull('gatekeeper_settings->enabled');
                }
            });
    }

    /**
     * Sites with no login-lockout layer at all: no Wordfence, no LLAR, and
     * Gatekeeper not effective. The subquery form keeps this usable from
     * plain DB::table('sites') callers too.
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeLoginUnprotected(Builder $query): Builder
    {
        return $query
            ->where('wordfence_enabled', false)
            ->where('llar_enabled', false)
            ->whereNotIn('id', self::query()->gatekeeperProtected()->select('id'));
    }

    /**
     * Plugin directories of WordPress plugins that limit or lock out failed
     * logins. Recognising one in the Companion snapshot means the site still
     * has a login limiter even though Gatekeeper is not running.
     *
     * @var list<string>
     */
    public const LOGIN_LIMITER_PLUGIN_DIRS = [
        'limit-login-attempts-reloaded',
        'limit-login-attempts',
        'wordfence',
        'loginizer',
        'wps-limit-login',
        'login-lockdown',
        'all-in-one-wp-security-and-firewall',
        'better-wp-security',
        'wp-cerber',
    ];

    /**
     * Sites that Control means to protect with Gatekeeper but that have no
     * login limiter at all: Gatekeeper is enabled for the site (per-site
     * override, or the fleet default on a Companion site), the plugin does
     * not advertise the `gatekeeper` capability (a Companion release without
     * it, or Companion gone), and neither Limit Login Attempts Reloaded,
     * Wordfence nor any other known login-limiter plugin is active.
     *
     * The nightly Gatekeeper push skips a site without the capability, so
     * without this check a plugin release that drops Gatekeeper leaves every
     * migrated site open to password guessing with nothing reporting it.
     * Empty while the Gatekeeper module is switched off: Control then has no
     * Gatekeeper intent for any site.
     *
     * @return Collection<int, Site>
     */
    public static function withLostLoginProtection(): Collection
    {
        try {
            if (! app(ModuleStateResolver::class)->isEnabled('gatekeeper')) {
                return new Collection;
            }
        } catch (\Throwable) {
            // An unreadable module table must not hide the check.
        }

        return self::query()
            ->loginProtectionLostCandidates()
            ->with('server:id,name')
            ->orderBy('domain')
            ->get()
            ->reject(fn (Site $site) => $site->hasActiveLoginLimiterPlugin())
            ->values();
    }

    /**
     * The SQL part of withLostLoginProtection(). The Companion-snapshot
     * plugin check cannot be expressed portably in SQL, so use
     * withLostLoginProtection() for the complete answer.
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeLoginProtectionLostCandidates(Builder $query): Builder
    {
        $fleetEnabled = self::fleetGatekeeperEnabled();

        return $query
            ->where('is_wordpress', true)
            ->where(function (Builder $q) use ($fleetEnabled) {
                // An explicit per-site "on" counts with or without Companion:
                // Companion going away is one of the ways Gatekeeper is lost.
                $q->where('gatekeeper_settings->enabled', true);

                if ($fleetEnabled) {
                    // The fleet default only reaches Companion sites.
                    $q->orWhere(function (Builder $inherit) {
                        $inherit->where('companion_installed', true)
                            ->where(function (Builder $o) {
                                $o->whereNull('gatekeeper_settings')
                                    ->orWhereNull('gatekeeper_settings->enabled');
                            });
                    });
                }
            })
            ->where(function (Builder $q) {
                $q->where('companion_installed', false)
                    ->orWhereNull('companion_capabilities')
                    ->orWhereJsonDoesntContain('companion_capabilities', 'gatekeeper');
            })
            ->where('llar_enabled', false)
            ->where('wordfence_enabled', false)
            ->hostMonitored();
    }

    /**
     * Whether the latest Companion snapshot lists an active plugin from
     * LOGIN_LIMITER_PLUGIN_DIRS. Snapshot slugs are plugin basenames
     * ("dir/file.php").
     */
    public function hasActiveLoginLimiterPlugin(): bool
    {
        $snapshot = is_array($this->companion_snapshot) ? $this->companion_snapshot : [];
        $plugins = $snapshot['plugins']['plugins'] ?? [];
        if (! is_array($plugins)) {
            return false;
        }

        foreach ($plugins as $plugin) {
            if (! is_array($plugin) || (empty($plugin['active']) && empty($plugin['network_active']))) {
                continue;
            }
            $dir = strtolower(explode('/', str_replace('\\', '/', (string) ($plugin['slug'] ?? '')))[0]);
            if (in_array($dir, self::LOGIN_LIMITER_PLUGIN_DIRS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Effective backup-relay cadence. A per-site value (standalone / unhosted
     * sites) wins; otherwise inherit the fleet setting from /settings/backup-relay.
     */
    public function backupRelayFrequency(): string
    {
        $own = (string) ($this->backup_relay_frequency ?? '');
        if (in_array($own, self::BACKUP_RELAY_FREQUENCIES, true)) {
            return $own;
        }

        try {
            $global = (string) app(Settings::class)->get(
                'backup_relay.frequency',
                config('clockwork.backup_relay.frequency', 'weekly'),
            );
        } catch (\Throwable) {
            $global = (string) config('clockwork.backup_relay.frequency', 'weekly');
        }

        return in_array($global, self::BACKUP_RELAY_FREQUENCIES, true) ? $global : 'weekly';
    }

    public function backupRelayMinIntervalHours(): int
    {
        return match ($this->backupRelayFrequency()) {
            'daily' => 20,
            'twice_weekly' => 72,
            default => 144,
        };
    }

    /**
     * Next 04:58 slot that the scheduler would consider this site due, based
     * on last archive + cadence. Daily uses calendar day (not the 20h floor)
     * so a 15:00 Backup Now does not skip tomorrow morning's run.
     */
    public function backupRelayNextScheduledAt(): ?Carbon
    {
        if (! $this->backup_relay_enabled) {
            return null;
        }

        $slot = now()->copy()->setTime(self::BACKUP_RELAY_SCHEDULE_HOUR, self::BACKUP_RELAY_SCHEDULE_MINUTE, 0);
        $last = $this->backup_relay_last_archived_at;
        $frequency = $this->backupRelayFrequency();

        if ($frequency === 'daily') {
            if ($last !== null && $last->isSameDay(now())) {
                return $slot->addDay();
            }

            return $slot->isPast() ? $slot->addDay() : $slot;
        }

        $earliest = $last !== null
            ? $last->copy()->addHours($this->backupRelayMinIntervalHours())
            : now();

        while ($slot->lt($earliest) || $slot->isPast()) {
            $slot->addDay();
        }

        return $slot;
    }

    /**
     * Whether care plan policies are globally active across the fleet.
     * When false, all sites are treated as covered for maintenance,
     * scans, and automated workflows, and care plan badges are suppressed.
     */
    public static function areCarePlansEnabled(): bool
    {
        try {
            return (bool) app(Settings::class)->get(
                'care_plans.enabled',
                config('clockwork.care_plans.enabled', true),
            );
        } catch (\Throwable) {
            return (bool) config('clockwork.care_plans.enabled', true);
        }
    }

    /**
     * Whether care plan features/benefits are active for this specific site.
     * When care plans are globally disabled, all sites return true.
     */
    public function isCarePlanActive(): bool
    {
        if (! static::areCarePlansEnabled()) {
            return true;
        }

        return (bool) $this->care_plan_enabled;
    }

    /**
     * Scope a query to only include sites eligible for care plan maintenance / scans.
     * When care plans are globally disabled, this scope includes all sites (no-op).
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeCarePlanEligible(Builder $query): Builder
    {
        if (! static::areCarePlansEnabled()) {
            return $query;
        }

        return $query->where('care_plan_enabled', true);
    }

    /**
     * "Is this site's hosting eligible for monitoring/scan loops at all."
     * SpinupWP sites: gated on their server not being ignored/staging
     * (Server::scopeMonitored). Pressable sites: always eligible — Pressable
     * has no server-level ignore/staging concept to check. Use this instead
     * of `whereHas('server', fn ($q) => $q->monitored())` directly so every
     * host-agnostic and Companion-gated command covers both providers
     * uniformly. Commands that are inherently SSH/server-specific (nginx log
     * tailing, apt updates, fail2ban, wp-config extraction) should keep the
     * plain server-only check — those genuinely have no Pressable
     * equivalent yet.
     */
    public function scopeHostMonitored(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereHas('server', fn (Builder $sq) => $sq->monitored())
                ->orWhereIn('hosting_provider', self::HOSTING_PROVIDERS_WITHOUT_SERVER);
        });
    }

    /**
     * Exclude sites whose domain matches the Monitoring → Settings ignore
     * list (e.g. `*.mystagingwebsite.com` staging clones). Uptime-monitoring
     * surfaces only — probe runner, monitoring board, /issues down list. The
     * try/catch mirrors areCarePlansEnabled(): a missing settings table on a
     * half-installed box must not take the query down.
     *
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    public function scopeNotDomainIgnored(Builder $query): Builder
    {
        try {
            return app(DomainIgnoreList::class)->applyExclusion($query);
        } catch (\Throwable) {
            return $query;
        }
    }

    /**
     * Sites sitting in uptime maintenance longer than UPTIME_STUCK_MAINTENANCE_HOURS.
     * Shared by IssueCounter and IssuesController so the nav badge matches the page.
     */
    public function scopeStuckInMaintenance(Builder $query): Builder
    {
        return $query
            ->where('uptime_state', self::UPTIME_STATE_MAINTENANCE)
            ->where('uptime_monitoring_enabled', true)
            ->where('uptime_maintenance_since', '<', now()->subHours(self::UPTIME_STUCK_MAINTENANCE_HOURS))
            ->whereNull('uptime_ignored_at')
            ->whereHas('server', fn ($q) => $q->where('is_ignored', false));
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function billComCustomer(): BelongsTo
    {
        return $this->belongsTo(BillComCustomer::class, 'bill_com_customer_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function workLogs(): HasMany
    {
        return $this->hasMany(SiteWorkLog::class);
    }

    public function ignoredIssues(): HasMany
    {
        return $this->hasMany(IgnoredIssue::class);
    }

    public function ingestExclusions(): HasMany
    {
        return $this->hasMany(SiteIngestExclusion::class);
    }

    /** @return BelongsToMany<NotificationRecipient, $this> */
    public function notificationRecipients(): BelongsToMany
    {
        return $this->belongsToMany(NotificationRecipient::class, 'site_notification_recipient')
            ->withTimestamps();
    }

    public function consolidatedInto(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'consolidated_into_site_id');
    }

    public function consolidatedSites(): HasMany
    {
        return $this->hasMany(Site::class, 'consolidated_into_site_id')->withoutGlobalScope('notArchived');
    }

    public function isConsolidated(): bool
    {
        return $this->consolidated_into_site_id !== null;
    }

    /**
     * Domains of all sites consolidated into this parent site (e.g. www/root aliases).
     *
     * @return list<string>
     */
    public function aliasDomains(): array
    {
        return $this->relationLoaded('consolidatedSites')
            ? $this->consolidatedSites->pluck('domain')->all()
            : $this->consolidatedSites()->pluck('domain')->all();
    }

    public function isIssueIgnored(string $issueType): bool
    {
        return $this->relationLoaded('ignoredIssues')
            ? $this->ignoredIssues->contains('issue_type', $issueType)
            : $this->ignoredIssues()->where('issue_type', $issueType)->exists();
    }

    /**
     * Identity check — "is this specifically Pressable" (native UI tools,
     * transport quirks like edge-cache purging, import guards). For a
     * cross-provider behavioral question that should generalize to a future
     * third provider, use $site->host()->supports(HostingProvider::CAP_*)
     * instead. Both are valid; they answer different questions.
     */
    public function isPressable(): bool
    {
        return $this->hosting_provider === self::HOSTING_PROVIDER_PRESSABLE;
    }

    /** Identity check — see isPressable() docblock. */
    public function isSpinupWp(): bool
    {
        return $this->hosting_provider === self::HOSTING_PROVIDER_SPINUPWP;
    }

    /** Identity check — see isPressable() docblock. */
    public function isWpEngine(): bool
    {
        return $this->hosting_provider === self::HOSTING_PROVIDER_WPENGINE;
    }

    /** Identity check — see isPressable() docblock. */
    public function isKinsta(): bool
    {
        return $this->hosting_provider === self::HOSTING_PROVIDER_KINSTA;
    }

    /** Identity check — see isPressable() docblock. */
    public function isCloudways(): bool
    {
        return $this->hosting_provider === self::HOSTING_PROVIDER_CLOUDWAYS;
    }

    /** Identity check — see isPressable() docblock. */
    public function isCustom(): bool
    {
        return $this->hosting_provider === self::HOSTING_PROVIDER_CUSTOM;
    }

    /** True when this site runs the open-source WordPress.org Clockwork Renegade plugin. */
    public function isRenegade(): bool
    {
        return $this->companion_variant === 'renegade';
    }

    /** True when this site runs the classic private Clockwork Companion mu-plugin. */
    public function isClassicCompanion(): bool
    {
        return $this->companion_variant !== 'renegade';
    }

    /**
     * Host pill for custom (no-server) sites: which plugin is the only
     * control channel. SpinupWP / Pressable sites never render this.
     */
    public function pluginOnlyHostLabel(): string
    {
        return $this->isRenegade() ? 'Renegade Only' : 'Companion Only';
    }

    public function host(): HostingProvider
    {
        return app(HostingProviderRegistry::class)->resolve($this->hosting_provider);
    }

    /**
     * Human-friendly display label for this site's hosting provider.
     */
    public function hostLabel(): string
    {
        try {
            return $this->host()->label();
        } catch (\Throwable) {
            return match ($this->hosting_provider) {
                self::HOSTING_PROVIDER_SPINUPWP => 'SpinupWP',
                self::HOSTING_PROVIDER_PRESSABLE => 'Pressable',
                self::HOSTING_PROVIDER_WPENGINE => 'WP Engine',
                self::HOSTING_PROVIDER_KINSTA => 'Kinsta',
                self::HOSTING_PROVIDER_CLOUDWAYS => 'Cloudways',
                self::HOSTING_PROVIDER_GRIDPANE => 'GridPane',
                self::HOSTING_PROVIDER_TURNKEYWP => 'TurnkeyWP',
                self::HOSTING_PROVIDER_CUSTOM => 'Custom / Standalone',
                default => ucfirst((string) $this->hosting_provider),
            };
        }
    }

    /**
     * On-disk WordPress root for SSH-based probes (checksum verification,
     * plugin detection). Prefers the recorded wp_path; only known-convention
     * providers get a fallback guess — an unrecorded path on a provider
     * whose on-disk layout isn't known here (e.g. Cloudways) is a real gap,
     * not something worth guessing at and silently getting wrong.
     */
    public function resolveWpPath(): ?string
    {
        if ($this->wp_path) {
            return $this->wp_path;
        }

        return match ($this->hosting_provider) {
            self::HOSTING_PROVIDER_SPINUPWP => "/sites/{$this->domain}/files",
            self::HOSTING_PROVIDER_TURNKEYWP => "/sites/{$this->domain}/files",
            self::HOSTING_PROVIDER_GRIDPANE => "/var/www/{$this->domain}/htdocs",
            default => null,
        };
    }

    /**
     * Whether traffic reporting is supported for this site.
     *
     * Traffic stats require either:
     * 1. Pressable API metrics (when on Pressable hosting and configured)
     * 2. Or access-log tailing over SSH on a linked server that has working
     *    or configured SSH credentials (e.g. SpinupWP, GridPane, custom VPS).
     *
     * If a host doesn't support SSH (and isn't Pressable) or if the server
     * lacks SSH setup, this returns false so Companion can hide the Traffic section.
     */
    public function supportsTrafficReport(): bool
    {
        if ($this->isPressable()) {
            return $this->host()->isConfigured();
        }

        if (! $this->host()->supports(HostingProvider::CAP_SSH)) {
            return false;
        }

        if (! $this->server) {
            return false;
        }

        return $this->server->hasSshWorking() || $this->server->hasSshConfigured();
    }

    public function threatLogs(): HasMany
    {
        return $this->hasMany(ThreatLog::class);
    }

    public function nginxLogCursors(): HasMany
    {
        return $this->hasMany(NginxLogCursor::class);
    }

    /**
     * @return HasMany<BlockedIp, $this>
     */
    public function blockedIps(): HasMany
    {
        return $this->hasMany(BlockedIp::class);
    }

    /**
     * @return HasMany<ContactFormTestRun, $this>
     */
    public function contactFormTestRuns(): HasMany
    {
        return $this->hasMany(ContactFormTestRun::class);
    }

    public function contactFormTests(): HasMany
    {
        return $this->hasMany(ContactFormTest::class)->orderBy('slot');
    }

    public function securityScans(): HasMany
    {
        return $this->hasMany(SiteSecurityScan::class);
    }

    /**
     * @return HasMany<SiteUptimeEvent, $this>
     */
    public function uptimeEvents(): HasMany
    {
        return $this->hasMany(SiteUptimeEvent::class);
    }

    public function performanceScans(): HasMany
    {
        return $this->hasMany(SitePerformanceScan::class);
    }

    public function fieldMetrics(): HasMany
    {
        return $this->hasMany(SiteFieldMetric::class);
    }

    public function latestFieldMetricPhone(): HasOne
    {
        return $this->hasOne(SiteFieldMetric::class)
            ->ofMany(
                ['collected_at' => 'max', 'id' => 'max'],
                fn ($query) => $query->where('form_factor', SiteFieldMetric::FORM_FACTOR_PHONE),
            );
    }

    public function latestFieldMetricDesktop(): HasOne
    {
        return $this->hasOne(SiteFieldMetric::class)
            ->ofMany(
                ['collected_at' => 'max', 'id' => 'max'],
                fn ($query) => $query->where('form_factor', SiteFieldMetric::FORM_FACTOR_DESKTOP),
            );
    }

    /**
     * Latest mobile-strategy performance scan. Mobile is Google's authoritative
     * SEO ranking surface — it's the "headline" score on the per-site tab.
     */
    public function latestPerformanceScanMobile(): HasOne
    {
        return $this->hasOne(SitePerformanceScan::class)
            ->ofMany(
                ['scanned_at' => 'max', 'id' => 'max'],
                fn ($query) => $query
                    ->where('strategy', SitePerformanceScan::STRATEGY_MOBILE)
                    ->where('status', SitePerformanceScan::STATUS_OK),
            );
    }

    /**
     * Latest desktop-strategy performance scan. The score most clients identify
     * with, since they evaluate their own site from a laptop most of the time.
     */
    public function latestPerformanceScanDesktop(): HasOne
    {
        return $this->hasOne(SitePerformanceScan::class)
            ->ofMany(
                ['scanned_at' => 'max', 'id' => 'max'],
                fn ($query) => $query
                    ->where('strategy', SitePerformanceScan::STRATEGY_DESKTOP)
                    ->where('status', SitePerformanceScan::STATUS_OK),
            );
    }

    /**
     * Latest Sucuri SiteCheck row for this site (any status). Drives the
     * per-site Security tab "SiteCheck" card and the fleet inventory pill.
     *
     * IMPORTANT: must use ofMany() with a constraint closure rather than
     * `->where(...)->latestOfMany('scanned_at')`. The latter applies the
     * scan_type filter only AFTER the subquery picks the globally-latest
     * scanned_at — so if the most recent scan on the site is a checksum
     * run, the SiteCheck relation silently resolves to NULL even though a
     * SiteCheck row exists. The closure form pushes the filter INTO the
     * subquery, so "latest of this type" works correctly per scan type.
     */
    public function latestSiteCheckScan(): HasOne
    {
        return $this->hasOne(SiteSecurityScan::class)
            ->ofMany(
                ['scanned_at' => 'max', 'id' => 'max'],
                fn ($query) => $query->where('scan_type', SiteSecurityScan::TYPE_SITECHECK),
            );
    }

    /**
     * Latest wp core verify-checksums row for this site (any status). See
     * latestSiteCheckScan() for why ofMany() is used instead of latestOfMany().
     */
    public function latestChecksumScan(): HasOne
    {
        return $this->hasOne(SiteSecurityScan::class)
            ->ofMany(
                ['scanned_at' => 'max', 'id' => 'max'],
                fn ($query) => $query->where('scan_type', SiteSecurityScan::TYPE_CORE_CHECKSUMS),
            );
    }

    /**
     * Compute the current SSL state for this site.
     *
     * - none: no cert tracked (cert_source=none or no expiry stored)
     * - green: cert valid, renewal date hasn't passed yet (or no renewal date for external certs)
     * - yellow: renewal date passed without the cert rolling forward — for SpinupWP/LE,
     *   that means LE auto-renew failed and we have ~6 weeks before expiry. For external,
     *   it means we're inside 30 days of expiry.
     * - red: cert has expired.
     */
    public function sslState(): string
    {
        if (in_array($this->cert_source, [self::CERT_SOURCE_NONE, self::CERT_SOURCE_REDIRECT_ONLY], true)
            || ! $this->cert_expires_at) {
            return self::SSL_STATE_NONE;
        }

        $now = Carbon::now();

        if ($this->cert_expires_at->lessThanOrEqualTo($now)) {
            return self::SSL_STATE_RED;
        }

        if ($this->cert_source === self::CERT_SOURCE_SPINUPWP_LE) {
            // LE missed-renewal warning: renewal window passed AND grace period elapsed
            // without the cert being replaced. The grace gives SpinupWP/LE time to actually
            // run the renewal cron — they don't fire at midnight on the renews date.
            $graceHours = (int) config('clockwork.monitoring.ssl_renewal_grace_hours', 48);
            if ($this->cert_renews_at && $this->cert_renews_at->copy()->addHours($graceHours)->lessThanOrEqualTo($now)) {
                return self::SSL_STATE_YELLOW;
            }

            return self::SSL_STATE_GREEN;
        }

        // External certs: warn at 30 days, otherwise green.
        // Carbon 3 returns SIGNED diffs — receiver later than argument is
        // negative. Here cert_expires_at is in the future (we already
        // returned RED above if it's expired), so $now->diffInDays($expires)
        // gives a positive number of days until expiry.
        if ($now->diffInDays($this->cert_expires_at) <= 30) {
            return self::SSL_STATE_YELLOW;
        }

        return self::SSL_STATE_GREEN;
    }

    public function sslStateLabel(): string
    {
        return match ($this->sslState()) {
            self::SSL_STATE_GREEN => 'SSL ok',
            self::SSL_STATE_YELLOW => 'SSL renewal',
            self::SSL_STATE_RED => 'SSL expired',
            default => 'No SSL',
        };
    }

    /**
     * Compute the current domain-expiration state for this site.
     *
     * - none: no expiration data yet (never RDAP-checked, or lookup failed every time).
     * - green: > 30 days until expiration.
     * - yellow: <= 30 days until expiration, OR the RDAP status is the
     *   registry's auto-renew grace period.
     * - red: <= 7 days until expiration, OR the RDAP status includes redemptionPeriod/pendingDelete
     *   (the domain may already be functionally lost even if the raw date hasn't passed).
     */
    public function domainExpirationState(): string
    {
        if (! $this->domain_expires_at) {
            return self::DOMAIN_EXPIRATION_STATE_NONE;
        }

        // Registries return this status in inconsistent shapes — some the
        // legacy EPP camelCase ('redemptionPeriod'), most the IANA RDAP
        // JSON status registry's own lowercase, space-separated form
        // ('redemption period') — so match case-insensitively against both.
        $badStatuses = ['redemptionperiod', 'redemption period', 'pendingdelete', 'pending delete'];
        if ($this->domain_rdap_status && in_array(strtolower($this->domain_rdap_status), $badStatuses, true)) {
            return self::DOMAIN_EXPIRATION_STATE_RED;
        }

        $now = Carbon::now();
        if ($this->domain_expires_at->lessThanOrEqualTo($now)) {
            return self::DOMAIN_EXPIRATION_STATE_RED;
        }

        $daysLeft = (int) $now->diffInDays($this->domain_expires_at, false);
        if ($daysLeft <= 7) {
            return self::DOMAIN_EXPIRATION_STATE_RED;
        }

        if ($daysLeft <= 30) {
            return self::DOMAIN_EXPIRATION_STATE_YELLOW;
        }

        // Registry auto-renew grace: the registry's date already shows next
        // year whether or not the registrant paid, so the registration may
        // have lapsed and be deleted within weeks. At risk until it clears.
        if ($this->domain_rdap_status && in_array(strtolower($this->domain_rdap_status), ['autorenewperiod', 'auto renew period'], true)) {
            return self::DOMAIN_EXPIRATION_STATE_YELLOW;
        }

        return self::DOMAIN_EXPIRATION_STATE_GREEN;
    }

    public function domainExpirationStateLabel(): string
    {
        return match ($this->domainExpirationState()) {
            self::DOMAIN_EXPIRATION_STATE_GREEN => 'Domain OK',
            self::DOMAIN_EXPIRATION_STATE_YELLOW => 'Domain renewal',
            self::DOMAIN_EXPIRATION_STATE_RED => 'Domain expiring',
            default => 'No domain data',
        };
    }

    public function seoStatusLabel(): string
    {
        if (! $this->seo_monitoring_enabled) {
            return 'Disabled';
        }

        if ($this->server?->isStaging()) {
            return $this->seo_indexable ? 'Indexable' : 'Protected from Search';
        }

        return $this->seo_indexable ? 'Indexable' : 'Blocking Search Engines';
    }

    /**
     * "Ignored" = probe still runs + state still recorded, but the site is
     * suppressed from Issues, the nav badge, and Mattermost alerts. Distinct
     * from `uptime_monitoring_enabled = false`, which stops probing entirely.
     * Use case: site is known down indefinitely (client offline, paused,
     * etc.) and we want to keep monitoring quietly so we know when it
     * recovers without polluting the daily work queue meanwhile.
     */
    public function isUptimeIgnored(): bool
    {
        return $this->uptime_ignored_at !== null;
    }

    public function isUptimeSlaExempt(): bool
    {
        return (bool) $this->uptime_sla_exempt;
    }

    /**
     * Latest TYPE_DOWN event (current or most recent completed outage).
     */
    public function latestDownEvent(): ?SiteUptimeEvent
    {
        if ($this->relationLoaded('uptimeEvents')) {
            return $this->uptimeEvents
                ->where('event_type', SiteUptimeEvent::TYPE_DOWN)
                ->sortByDesc(fn (SiteUptimeEvent $event) => $event->event_at?->getTimestamp() ?? 0)
                ->first();
        }

        return $this->uptimeEvents()
            ->where('event_type', SiteUptimeEvent::TYPE_DOWN)
            ->orderByDesc('event_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Current outage is SLA-exempt via standing site policy or this incident's down event.
     */
    public function isCurrentOutageSlaExempt(): bool
    {
        if ($this->uptime_state !== 'down') {
            return false;
        }

        return $this->isUptimeSlaExempt() || (bool) $this->latestDownEvent()?->is_sla_exempt;
    }

    /**
     * Compute rolling uptime percentage over the given days (defaults to 30 days).
     */
    public function computeUptimePercentage(int $days = 30): float
    {
        if (! $this->uptime_monitoring_enabled) {
            return 100.0;
        }

        $calc = app(UptimeStatsCalculator::class);
        $pct = $calc->siteUptime($this, now()->subDays($days), now());

        return $pct ?? ($this->uptime_state === 'down' ? 0.0 : 100.0);
    }

    public const DEFAULT_DASHBOARD_LAYOUT = [
        'updates',
        'uptime',
        'performance',
        'backups',
        'traffic',
        'notes',
        'work_logs',
        'security',
        'seo',
        'forms',
    ];

    /**
     * Return the ordered list of widget keys for this site's dashboard.
     * Appends any newly introduced default widgets if missing from a saved custom layout.
     *
     * @return array<string>
     */
    public function resolvedDashboardLayout(): array
    {
        $saved = is_array($this->dashboard_layout) ? $this->dashboard_layout : [];
        if (empty($saved)) {
            return self::DEFAULT_DASHBOARD_LAYOUT;
        }

        // Filter to only valid known widgets, preserving operator's order
        $ordered = array_values(array_intersect($saved, self::DEFAULT_DASHBOARD_LAYOUT));

        // Append any default widgets that weren't in the saved list
        $missing = array_diff(self::DEFAULT_DASHBOARD_LAYOUT, $ordered);

        return array_values(array_merge($ordered, $missing));
    }

    public const DEFAULT_SETTINGS_LAYOUT = [
        'cert',
        'cloudflare',
        'security',
        'server_tools',
        'care_plan',
        'uptime',
        'status',
        'companion',
        'forms',
        'gatekeeper',
    ];

    /**
     * Return the ordered list of card keys for this site's Settings tab.
     * Appends any newly introduced default cards if missing from a saved custom layout.
     *
     * @return array<string>
     */
    public function resolvedSettingsLayout(): array
    {
        $saved = is_array($this->settings_layout) ? $this->settings_layout : [];
        if (empty($saved)) {
            return self::DEFAULT_SETTINGS_LAYOUT;
        }

        $ordered = array_values(array_intersect($saved, self::DEFAULT_SETTINGS_LAYOUT));
        $missing = array_diff(self::DEFAULT_SETTINGS_LAYOUT, $ordered);

        return array_values(array_merge($ordered, $missing));
    }

    /**
     * Get the public URL for the site's screenshot.
     * Serves locally cached file if available; otherwise falls back to Automattic mShots.
     */
    public function screenshotUrl(): string
    {
        // Cached screenshots are private; see SiteScreenshotService::DISK.
        if ($this->screenshot_path && app(SiteScreenshotService::class)->storedPath($this) !== null) {
            return route('sites.screenshot', [
                'site' => $this,
                'v' => $this->screenshot_captured_at?->getTimestamp(),
            ]);
        }

        // Automattic mShots: free public high-quality screenshot renderer
        $target = 'https://'.$this->domain;

        return 'https://s0.wp.com/mshots/v1/'.rawurlencode($target).'?w=600';
    }

    public function isMaintenance(): bool
    {
        return $this->uptime_state === self::UPTIME_STATE_MAINTENANCE;
    }

    public function isUptimeProbeBlocked(): bool
    {
        return $this->uptime_state === self::UPTIME_STATE_PROBE_BLOCKED;
    }

    /**
     * Return a consolidated status color for visual cards ('green', 'yellow', 'red').
     */
    public function healthColor(): string
    {
        if ($this->uptime_state === 'down') {
            return 'red';
        }

        if ($this->sslState() === self::SSL_STATE_RED) {
            return 'red';
        }

        if ($this->uptime_state === 'unknown' || $this->uptime_state === self::UPTIME_STATE_MAINTENANCE || $this->uptime_state === self::UPTIME_STATE_PROBE_BLOCKED || $this->sslState() === self::SSL_STATE_YELLOW) {
            return 'yellow';
        }

        return 'green';
    }
}
