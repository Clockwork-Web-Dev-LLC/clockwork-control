<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ip
 * @property ?int $server_id
 * @property ?int $site_id
 * @property string $source wordfence|llar|nginx|manual
 * @property ?string $reason
 * @property ?string $llm_verdict malicious|suspicious|benign
 * @property ?string $llm_reasoning
 * @property ?string $decision approved|dismissed|auto
 * @property ?string $decided_by manual|auto|retention|…
 * @property ?Carbon $banned_at
 * @property ?Carbon $expires_at
 * @property ?Carbon $unbanned_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read ?Server $server
 * @property-read ?Site $site
 */
class BlockedIp extends Model
{
    use HasFactory;

    public const SOURCE_GATEKEEPER = 'gatekeeper';

    public const SOURCE_WORDFENCE = 'wordfence';

    public const SOURCE_LLAR = 'llar';

    public const SOURCE_NGINX = 'nginx';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_EXPLOIT_SHIELD = 'exploit_shield';

    public const VERDICT_MALICIOUS = 'malicious';

    public const VERDICT_SUSPICIOUS = 'suspicious';

    public const VERDICT_BENIGN = 'benign';

    public const DECISION_APPROVED = 'approved';

    public const DECISION_DISMISSED = 'dismissed';

    public const DECISION_AUTO = 'auto';

    protected $fillable = [
        'ip',
        'server_id',
        'site_id',
        'source',
        'reason',
        'llm_verdict',
        'llm_reasoning',
        'decision',
        'decided_by',
        'banned_at',
        'expires_at',
        'unbanned_at',
    ];

    protected function casts(): array
    {
        return [
            'banned_at' => 'datetime',
            'expires_at' => 'datetime',
            'unbanned_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Rows whose ban is still in force: not lifted, and not past expires_at.
     * fail2ban releases every ban on its own after the jail bantime, so a row
     * that was never unbanned is not necessarily still blocking anyone.
     *
     * @param  Builder<BlockedIp>  $query
     * @return Builder<BlockedIp>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('unbanned_at')
            ->where(function (Builder $q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            });
    }

    /**
     * Whether a fail2ban ban for $ip on $server is still needed by an active
     * row other than $excludeIds. fail2ban holds one ban per IP per server,
     * so releasing it for one row releases it for every row. A row on that
     * server covers it; so does an active Exploit Shield row when Exploit
     * Shield bans fleet-wide.
     *
     * @param  array<int, int>  $excludeIds
     */
    public static function coveredByOtherActiveBan(string $ip, Server $server, array $excludeIds = [], bool $exploitShieldFleetWide = true): bool
    {
        return static::query()
            ->active()
            ->where('ip', $ip)
            ->when($excludeIds !== [], fn (Builder $q) => $q->whereNotIn('id', $excludeIds))
            ->where(function (Builder $q) use ($server, $exploitShieldFleetWide) {
                $q->where('server_id', $server->id);
                if ($exploitShieldFleetWide) {
                    $q->orWhere('source', self::SOURCE_EXPLOIT_SHIELD);
                }
            })
            ->exists();
    }

    public function isActive(): bool
    {
        if ($this->unbanned_at !== null) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        return $this->banned_at !== null;
    }
}
