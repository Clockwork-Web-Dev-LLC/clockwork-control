<?php

namespace Modules\ClientReports\Support;

use Carbon\CarbonImmutable;

/**
 * Wording and number formats for the SEO and Analytics report sections,
 * shared by the preview page (and PDF), the HTML email and the text email so
 * the three say the same thing.
 */
final class SearchReportFormat
{
    public static function number(mixed $value, int $decimals = 0): string
    {
        return $value === null ? '—' : number_format((float) $value, $decimals);
    }

    public static function percent(mixed $value, int $decimals = 1): string
    {
        return $value === null ? '—' : rtrim(rtrim(number_format((float) $value, $decimals), '0'), '.').'%';
    }

    /** "Oct 2026" from "2026-10". */
    public static function month(?string $ym, string $format = 'M Y'): string
    {
        return $ym === null ? '' : CarbonImmutable::createFromFormat('Y-m-d', $ym.'-01')->format($format);
    }

    /**
     * The change against last month as short text with a direction:
     * ['text' => '+12%', 'tone' => 'up'|'down'|'flat'|null]. For average
     * position a lower number is better, so $lowerIsBetter flips the tone.
     *
     * @param  array<string, mixed>  $metric  value, previous, change, change_pct
     * @return array{text: ?string, tone: ?string}
     */
    public static function change(array $metric, bool $lowerIsBetter = false, bool $absolute = false): array
    {
        $delta = $absolute ? ($metric['change'] ?? null) : ($metric['change_pct'] ?? null);
        if ($delta === null) {
            return ['text' => null, 'tone' => null];
        }

        $delta = (float) $delta;
        $text = ($delta > 0 ? '+' : '').($absolute ? number_format($delta, 1) : rtrim(rtrim(number_format($delta, 1), '0'), '.').'%');
        $better = $lowerIsBetter ? $delta < 0 : $delta > 0;

        return ['text' => $text, 'tone' => abs($delta) < 0.05 ? 'flat' : ($better ? 'up' : 'down')];
    }

    /**
     * A tracked keyword's movement in words or as places gained or lost.
     *
     * @param  array<string, mixed>  $row
     * @return array{text: string, tone: ?string}
     */
    public static function keywordMove(array $row): array
    {
        return match (true) {
            ($row['movement'] ?? null) === 'new' => ['text' => 'New', 'tone' => null],
            ($row['movement'] ?? null) === 'entered' => ['text' => 'Now ranking', 'tone' => 'up'],
            ($row['movement'] ?? null) === 'dropped_out' => ['text' => 'Dropped out', 'tone' => 'down'],
            ($row['change'] ?? null) === null || (int) $row['change'] === 0 => ['text' => '—', 'tone' => 'flat'],
            (int) $row['change'] > 0 => ['text' => '▲ '.(int) $row['change'], 'tone' => 'up'],
            default => ['text' => '▼ '.abs((int) $row['change']), 'tone' => 'down'],
        };
    }

    /** A rank as text: "4", or "Not in top 100" when the check found no result. */
    public static function position(mixed $position): string
    {
        return $position === null ? 'Not in top 100' : (string) (int) $position;
    }

    /** "generate_lead" → "Generate lead". */
    public static function eventLabel(string $event): string
    {
        return ucfirst(str_replace('_', ' ', $event));
    }

    /**
     * The trend as bars scaled 0–100, oldest first. A month with no data has
     * a null height so the chart leaves a gap rather than drawing a zero.
     *
     * @param  list<array<string, mixed>>  $trend
     * @return list<array{month: string, label: string, value: ?int, height: ?int}>
     */
    public static function bars(array $trend, string $key = 'organic_sessions'): array
    {
        $max = max(1, (int) collect($trend)->max(fn (array $r) => (int) ($r[$key] ?? 0)));

        return array_map(fn (array $r) => [
            'month' => (string) $r['month'],
            'label' => self::month((string) $r['month'], 'M'),
            'value' => $r[$key] === null ? null : (int) $r[$key],
            'height' => $r[$key] === null ? null : (int) max(2, round(((int) $r[$key]) / $max * 100)),
        ], $trend);
    }

    /** Whether the trend has at least two months with data, enough for a chart. */
    public static function hasTrend(array $trend, string $key = 'organic_sessions'): bool
    {
        return collect($trend)->filter(fn (array $r) => ($r[$key] ?? null) !== null)->count() >= 2;
    }
}
