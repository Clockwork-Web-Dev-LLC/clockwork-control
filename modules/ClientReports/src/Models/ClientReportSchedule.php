<?php

namespace Modules\ClientReports\Models;

use App\Models\Site;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\ClientReports\Services\UnsentReportRecipients;

/**
 * @property int $id
 * @property int $site_id
 * @property ?int $template_id
 * @property string $frequency
 * @property string $delivery_mode
 * @property array $recipients
 * @property bool $is_enabled
 * @property ?Carbon $recipients_changed_at when recipients, frequency or is_enabled last really changed
 * @property ?string $recipients_review_reason why an operator must check the recipients before anything is sent, or null
 * @property ?Carbon $last_sent_at
 * @property ?Carbon $next_run_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Site $site
 * @property-read ?ClientReportTemplate $template
 */
class ClientReportSchedule extends Model
{
    use HasFactory;

    public const MODE_AUTO = 'auto';

    public const MODE_DRAFT = 'draft';

    /**
     * No longer offered. Every run reports on the previous calendar month,
     * so a weekly schedule only recompiled that month each week and the
     * client still got one report a month. The value can still arrive (from
     * WordPress, an old form, an old row): it is stored and run as monthly.
     */
    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    /**
     * recipients_review_reason when the site moved to another client, or its
     * client's contact addresses changed: the recipients are a copy taken
     * when the schedule was set up, so they may now be someone else's.
     */
    public const REVIEW_CLIENT_CHANGED = 'This site\'s client, or the client\'s contact addresses, changed after the report recipients were set. Check the schedule\'s recipients and save it to confirm them.';

    /**
     * recipients_review_reason when WordPress shows other recipients than
     * Control and its edit time can't say which side is newer.
     */
    public const REVIEW_WORDPRESS_DIFFERS = 'WordPress shows different report recipients than this schedule, and its edit time can\'t be used to tell which is newer. Check the schedule\'s recipients and save it to confirm them.';

    protected $table = 'client_report_schedules';

    protected $fillable = [
        'site_id',
        'template_id',
        'frequency',
        'delivery_mode',
        'recipients',
        'is_enabled',
        'recipients_changed_at',
        'recipients_review_reason',
        'last_sent_at',
        'next_run_at',
    ];

    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'is_enabled' => 'boolean',
            'recipients_changed_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'next_run_at' => 'datetime',
        ];
    }

    /**
     * The settings a client can also edit from WordPress. A change to any of
     * them is what the recipient sync means by "this side was edited".
     */
    public const SYNCED_ATTRIBUTES = ['recipients', 'frequency', 'is_enabled'];

    protected static function booted(): void
    {
        // Stamp real edits here, in one place, rather than in every caller:
        // the sync compares this against WordPress's edit time, so a caller
        // that forgot to stamp would have its edit overwritten. updated_at
        // cannot be used — report runs bump it without changing any of these.
        static::saving(function (self $schedule) {
            if ($schedule->isDirty(self::SYNCED_ATTRIBUTES) && ! $schedule->isDirty('recipients_changed_at')) {
                $schedule->recipients_changed_at = $schedule->freshTimestamp();
            }
        });

        // A report that is compiled but not yet sent keeps its own copy of
        // the recipients, and Send emails that copy. Whatever changed the
        // schedule's list (the edit form, a client's edit in wp-admin, a CSV
        // import), the unsent copies follow here, so no caller can forget.
        static::saved(function (self $schedule) {
            if ($schedule->wasChanged(['recipients', 'recipients_review_reason'])) {
                app(UnsentReportRecipients::class)->bringInLine($schedule);
            }
        });
    }

    /** Always monthly: see FREQUENCY_WEEKLY. */
    protected function frequency(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => self::FREQUENCY_MONTHLY,
            set: fn (?string $value) => self::FREQUENCY_MONTHLY,
        );
    }

    public function needsRecipientReview(): bool
    {
        return $this->recipients_review_reason !== null && $this->recipients_review_reason !== '';
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ClientReportTemplate::class, 'template_id');
    }

    public function isDue(): bool
    {
        return $this->next_run_at === null || $this->next_run_at->isPast();
    }

    public function computeNextRun(?Carbon $from = null): Carbon
    {
        $base = ($from ?? now())->copy();

        // Snap to midnight so the next run is due before the 06:00 scheduler tick.
        // Using the send time itself (e.g. 06:03 after a long batch) meant the next
        // tick at 06:00:00 saw it as not-yet-due and slipped a day every cycle.
        // Always the 1st, which matches the report period (the previous
        // calendar month).
        return $base->addMonthNoOverflow()->startOfMonth();
    }

    public function advanceNextRun(): void
    {
        // Always base the next run on now(), not the schedule's own (possibly
        // still-future) next_run_at — sendNow()/--force run unconditionally,
        // regardless of due date. Chaining from a not-yet-due next_run_at
        // would silently skip the originally planned dispatch and push the
        // cadence forward an extra cycle every time someone tests "Run Now".
        $this->update([
            'next_run_at' => $this->computeNextRun(),
        ]);
    }
}
