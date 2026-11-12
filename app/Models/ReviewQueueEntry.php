<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ip
 * @property ?int $server_id
 * @property ?int $site_id
 * @property string $source llm|llar|wordfence|nginx|manual
 * @property ?string $reason
 * @property ?string $llm_verdict malicious|suspicious|benign
 * @property ?string $llm_reasoning
 * @property ?float $llm_score
 * @property ?array<string, mixed> $evidence
 * @property string $status pending|queued_for_ban|approved|dismissed|failed
 * @property ?Carbon $decided_at
 * @property ?string $decided_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read ?Server $server
 * @property-read ?Site $site
 */
class ReviewQueueEntry extends Model
{
    use HasFactory;

    protected $table = 'review_queue';

    public const STATUS_PENDING = 'pending';

    // Approved by a human but the actual fail2ban call hasn't fired yet — picked up by
    // clockwork:process-pending-bans on the next scheduler tick. We keep this distinct
    // from "approved" so the UI can show "queued" feedback and the processor knows what
    // to grab.
    public const STATUS_QUEUED_FOR_BAN = 'queued_for_ban';

    // Claimed by one clockwork:process-pending-bans run that is issuing the
    // ban right now. Overlapping runs skip it; a claim older than
    // ProcessPendingBans::STALE_CLAIM_MINUTES (a crashed run) is re-claimed.
    public const STATUS_PROCESSING = 'processing';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_FAILED = 'failed';

    public const VERDICT_MALICIOUS = 'malicious';

    public const VERDICT_SUSPICIOUS = 'suspicious';

    public const VERDICT_BENIGN = 'benign';

    public const SOURCE_LLM = 'llm';

    public const SOURCE_GATEKEEPER = 'gatekeeper';

    public const SOURCE_LLAR = 'llar';

    public const SOURCE_WORDFENCE = 'wordfence';

    public const SOURCE_NGINX = 'nginx';

    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'ip',
        'server_id',
        'site_id',
        'source',
        'reason',
        'llm_verdict',
        'llm_reasoning',
        'llm_score',
        'evidence',
        'status',
        'decided_at',
        'decided_by',
    ];

    protected function casts(): array
    {
        return [
            'llm_score' => 'float',
            'evidence' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    /** How many distinct lockout event keys an entry remembers (oldest dropped first). */
    public const MAX_EVENT_KEYS = 100;

    /**
     * Identify one lockout event as reported by a site. The pullers return
     * every lockout that is *still active* on every pull, so the same
     * lockout is seen again and again until it expires; only a new expiry
     * timestamp (or a different site) is a new event.
     */
    public static function lockoutEventKey(?int $siteId, ?\DateTimeInterface $expiresAt, string $qualifier = ''): string
    {
        return implode('|', [
            (string) $siteId,
            $expiresAt ? (string) $expiresAt->getTimestamp() : 'none',
            $qualifier,
        ]);
    }

    /**
     * Fold one sighting into an entry's evidence. `occurrences` only grows
     * when $eventKey has not been seen before, so it counts distinct
     * lockouts rather than how many pulls happened while one was active.
     *
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    public static function withLockoutEvent(array $evidence, string $eventKey): array
    {
        $keys = $evidence['event_keys'] ?? null;

        if (! is_array($keys)) {
            // Entries written before event keys were tracked counted every
            // pull, so their occurrences can't be trusted. Start over from
            // this sighting.
            $evidence['event_keys'] = [$eventKey];
            $evidence['occurrences'] = 1;

            return $evidence;
        }

        if (in_array($eventKey, $keys, true)) {
            return $evidence;
        }

        $keys[] = $eventKey;
        $evidence['event_keys'] = array_values(array_slice($keys, -self::MAX_EVENT_KEYS));
        $evidence['occurrences'] = (int) ($evidence['occurrences'] ?? 1) + 1;

        return $evidence;
    }

    /**
     * Number of distinct lockout events behind this entry — what the
     * repeat-offender threshold is measured against. An entry with no
     * event keys (written before they were tracked, or created by hand)
     * counts as one event, because its occurrences counter may just be
     * the number of pulls that saw a single lockout.
     */
    public function distinctLockoutEvents(): int
    {
        $evidence = $this->evidence ?? [];

        if (! is_array($evidence['event_keys'] ?? null)) {
            return 1;
        }

        return max(1, (int) ($evidence['occurrences'] ?? count($evidence['event_keys'])));
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
