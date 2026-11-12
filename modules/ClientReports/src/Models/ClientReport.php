<?php

namespace Modules\ClientReports\Models;

use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\ClientReports\Services\ClientReportCompiler;

/**
 * @property int $id
 * @property int $site_id
 * @property ?int $client_id whose report it is: the site's client when it was compiled
 * @property ?int $template_id
 * @property ?int $schedule_id
 * @property string $title
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property array $sections_data
 * @property ?string $client_name
 * @property ?string $client_email
 * @property string $status
 * @property ?Carbon $sent_at
 * @property ?list<string> $sent_to
 * @property string $public_token
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Site $site
 * @property-read ?ClientReportTemplate $template
 * @property-read ?ClientReportSchedule $schedule
 */
class ClientReport extends Model
{
    use HasFactory;

    public const STATUS_GENERATED = 'generated';

    public const STATUS_SENT = 'sent';

    /** A newer report for the same schedule and period replaced this one before it reached anyone. */
    public const STATUS_SUPERSEDED = 'superseded';

    protected $table = 'client_reports';

    protected $fillable = [
        'site_id',
        'client_id',
        'template_id',
        'schedule_id',
        'title',
        'period_start',
        'period_end',
        'sections_data',
        'client_name',
        'client_email',
        'status',
        'sent_at',
        'sent_to',
        'public_token',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'sections_data' => 'array',
            'sent_at' => 'datetime',
            'sent_to' => 'array',
        ];
    }

    /**
     * Scheduled reports store every recipient comma-joined in client_email,
     * so it has to be split before it can be used as an address.
     *
     * @return list<string>
     */
    public static function parseRecipients(?string $input): array
    {
        $parts = preg_split('/[\s,;]+/', (string) $input) ?: [];

        return self::uniqueAddresses(array_filter($parts, fn (string $part) => $part !== ''));
    }

    /**
     * Addresses with duplicates removed ignoring case ("Jane@x.com" and
     * "jane@x.com" are one inbox), keeping the first spelling.
     *
     * @param  iterable<string>  $addresses
     * @return list<string>
     */
    public static function uniqueAddresses(iterable $addresses): array
    {
        $unique = [];
        foreach ($addresses as $address) {
            $unique[strtolower($address)] ??= $address;
        }

        return array_values($unique);
    }

    /**
     * $addresses without those in $without, ignoring case.
     *
     * @param  list<string>  $addresses
     * @param  list<string>  $without
     * @return list<string>
     */
    public static function addressesWithout(array $addresses, array $without): array
    {
        $skip = array_map('strtolower', $without);

        return array_values(array_filter($addresses, fn (string $address) => ! in_array(strtolower($address), $skip, true)));
    }

    /** @return list<string> */
    public function recipients(): array
    {
        return self::parseRecipients($this->client_email);
    }

    /**
     * Who pressing Send emails: everyone on the report, except that a partly
     * sent report only goes to the addresses that don't have it yet.
     *
     * @return list<string>
     */
    public function recipientsToSend(): array
    {
        if ($this->status === self::STATUS_SENT) {
            return $this->recipients();
        }

        return self::addressesWithout($this->recipients(), $this->sent_to ?? []);
    }

    /**
     * Whether this report was compiled before the report rules it would be
     * read under now (meta.schema_version below the compiler's). Its stored
     * figures were worked out the old way, so it mustn't reach anyone who
     * hasn't already got it: recompile it (or generate a new one) first.
     */
    public function isStale(): bool
    {
        $data = is_array($this->sections_data) ? $this->sections_data : [];

        return (int) ($data['meta']['schema_version'] ?? 0) < ClientReportCompiler::SCHEMA_VERSION;
    }

    /**
     * Whether the Recompile action may refresh this report from current
     * data: only a scheduled report that hasn't reached anyone (still
     * generated, nobody in sent_to). A sent or partly sent report is a
     * record of what the client got, a superseded one has a newer copy, and
     * a hand-generated one has no schedule to recompile it from.
     */
    public function canRecompile(): bool
    {
        return $this->schedule_id !== null
            && $this->status === self::STATUS_GENERATED
            && empty($this->sent_to);
    }

    protected static function booted(): void
    {
        static::creating(function (ClientReport $report) {
            if (empty($report->public_token)) {
                $report->public_token = Str::random(40);
            }

            // Whose report this is, fixed when it is compiled: a client's
            // report history is read from here, and keeps showing what that
            // client was sent after the site moves to someone else.
            if ($report->client_id === null && $report->site_id !== null) {
                $report->client_id = Site::query()->withoutGlobalScopes()->whereKey($report->site_id)->value('client_id');
            }
        });
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ClientReportTemplate::class, 'template_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ClientReportSchedule::class, 'schedule_id');
    }
}
