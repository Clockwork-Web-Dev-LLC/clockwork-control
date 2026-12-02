{{-- Daily clicks and impressions as an inline SVG: no script, so it prints,
     works with scripts off and reads the theme's colours. $daily comes from
     ClientOverview::daily(). A day with no stored row leaves a gap. --}}
@php
    $days = $daily['days'];
    $count = count($days);
    $W = 960; $H = 260; $L = 48; $R = 56; $T = 14; $B = 30;
    $plotW = $W - $L - $R; $plotH = $H - $T - $B;
    $x = fn (int $i): float => round($L + ($count > 1 ? $i / ($count - 1) : 0) * $plotW, 1);
    $index = array_flip(array_column($days, 'date'));
    // Dates outside the window pin to its edges.
    $xOf = function (string $date) use ($index, $daily, $x, $count): float {
        if ($date <= $daily['start']) { return $x(0); }
        if ($date >= $daily['end']) { return $x($count - 1); }
        return $x($index[$date] ?? 0);
    };
    $nice = function (int $max): int {
        if ($max <= 0) { return 1; }
        $pow = 10 ** floor(log10($max));
        foreach ([1, 2, 2.5, 5, 10] as $m) { if ($max <= $m * $pow) { return (int) ceil($m * $pow); } }
        return $max;
    };
    $maxClicks = $nice((int) max(array_map(fn ($d) => $d['clicks'] ?? 0, $days) ?: [0]));
    $maxImpr = $nice((int) max(array_map(fn ($d) => $d['impressions'] ?? 0, $days) ?: [0]));
    $path = function (string $key, int $max) use ($days, $x, $T, $plotH): string {
        $d = ''; $pen = false;
        foreach ($days as $i => $day) {
            if ($day[$key] === null) { $pen = false; continue; }
            $y = round($T + $plotH - ($day[$key] / $max) * $plotH, 1);
            $d .= ($pen ? 'L' : 'M').$x($i).' '.$y.' ';
            $pen = true;
        }
        return trim($d);
    };
    $short = fn (int $n): string => $n >= 1000000 ? rtrim(rtrim(number_format($n / 1000000, 1), '0'), '.').'M'
        : ($n >= 1000 ? rtrim(rtrim(number_format($n / 1000, 1), '0'), '.').'k' : (string) $n);
    $hasData = (bool) array_filter($days, fn ($d) => $d['clicks'] !== null);
    $totalClicks = array_sum(array_map(fn ($d) => $d['clicks'] ?? 0, $days));
    $totalImpr = array_sum(array_map(fn ($d) => $d['impressions'] ?? 0, $days));
    $fmtDate = fn (string $d) => \Carbon\CarbonImmutable::parse($d)->format('M j');
@endphp

@if (! $hasData)
    <div class="px-5 py-10 text-center" data-chart-empty>
        <p class="text-sm text-[var(--color-ink-muted)]">No daily Search Console data is stored for the last {{ $count }} days yet.</p>
        <p class="text-xs text-[var(--color-ink-soft)] mt-1">The first sync pulls 16 months. If it has run, check the status in the header above.</p>
    </div>
@else
    <div class="px-5 pt-4 flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-[var(--color-ink-muted)]">
        <span class="inline-flex items-center gap-1.5"><span class="inline-block w-4 h-0.5 bg-[var(--color-primary-600)]"></span> Clicks <span class="font-data text-[var(--color-ink-strong)]">{{ number_format($totalClicks) }}</span></span>
        <span class="inline-flex items-center gap-1.5"><span class="inline-block w-4 border-t-2 border-dashed border-[var(--color-ink-soft)]"></span> Impressions <span class="font-data text-[var(--color-ink-strong)]">{{ number_format($totalImpr) }}</span></span>
        @if ($daily['outages'] !== [])
            <span class="inline-flex items-center gap-1.5"><span class="inline-block w-3 h-3 rounded-sm bg-[var(--color-status-red)] opacity-25"></span> Site down</span>
        @endif
        @if ($daily['annotations'] !== [])
            <span class="inline-flex items-center gap-1.5"><span class="inline-block h-3 border-l-2 border-dotted border-[var(--color-status-yellow)]"></span> Note</span>
        @endif
    </div>
    <div class="px-3 pb-2 overflow-x-auto">
        <svg viewBox="0 0 {{ $W }} {{ $H }}" class="w-full min-w-[560px] h-auto" role="img" data-daily-chart data-days="{{ $count }}"
             aria-label="Daily clicks and impressions, {{ $fmtDate($daily['start']) }} to {{ $fmtDate($daily['end']) }}: {{ number_format($totalClicks) }} clicks, {{ number_format($totalImpr) }} impressions.">
            {{-- grid and the two scales --}}
            @foreach ([0, 0.5, 1] as $f)
                @php $gy = round($T + $plotH - $f * $plotH, 1); @endphp
                <line x1="{{ $L }}" x2="{{ $W - $R }}" y1="{{ $gy }}" y2="{{ $gy }}" stroke="var(--color-border-light)" stroke-width="1" />
                <text x="{{ $L - 6 }}" y="{{ $gy + 3 }}" text-anchor="end" font-size="10" fill="var(--color-primary-600)">{{ $short((int) round($maxClicks * $f)) }}</text>
                <text x="{{ $W - $R + 6 }}" y="{{ $gy + 3 }}" text-anchor="start" font-size="10" fill="var(--color-ink-soft)">{{ $short((int) round($maxImpr * $f)) }}</text>
            @endforeach

            {{-- month starts along the bottom --}}
            @foreach ($days as $i => $day)
                @if (substr($day['date'], 8, 2) === '01' || $i === 0)
                    <text x="{{ $x($i) }}" y="{{ $H - 10 }}" text-anchor="{{ $i === 0 ? 'start' : 'middle' }}" font-size="10" fill="var(--color-ink-soft)">{{ $fmtDate($day['date']) }}</text>
                @endif
            @endforeach

            {{-- outages: a band from down to up --}}
            @foreach ($daily['outages'] as $o)
                @php $x1 = $xOf($o['down_on']); $x2 = max($x1 + 3, $xOf($o['up_on'] ?? $daily['end'])); @endphp
                <rect x="{{ $x1 }}" y="{{ $T }}" width="{{ round($x2 - $x1, 1) }}" height="{{ $plotH }}" fill="var(--color-status-red)" opacity="0.18" data-outage>
                    <title>Site down {{ $fmtDate($o['down_on']) }}{{ $o['up_on'] ? ' to '.$fmtDate($o['up_on']) : ', still down' }}</title>
                </rect>
            @endforeach

            {{-- days Search Console can still revise --}}
            @if ($daily['may_change_from'] <= $daily['end'] && $daily['may_change_from'] > $daily['start'])
                @php $mx = $xOf($daily['may_change_from']); @endphp
                <rect x="{{ $mx }}" y="{{ $T }}" width="{{ round($W - $R - $mx, 1) }}" height="{{ $plotH }}" fill="var(--color-ink-soft)" opacity="0.08">
                    <title>Days from {{ $fmtDate($daily['may_change_from']) }} can still change</title>
                </rect>
            @endif

            <path d="{{ $path('impressions', $maxImpr) }}" fill="none" stroke="var(--color-ink-soft)" stroke-width="1.5" stroke-dasharray="4 3" stroke-linejoin="round" />
            <path d="{{ $path('clicks', $maxClicks) }}" fill="none" stroke="var(--color-primary-600)" stroke-width="2" stroke-linejoin="round" />

            {{-- annotations: a dotted line where each starts --}}
            @foreach ($daily['annotations'] as $n => $a)
                @php $ax = $xOf($a['starts_on']); @endphp
                <g data-annotation>
                    <line x1="{{ $ax }}" x2="{{ $ax }}" y1="{{ $T }}" y2="{{ $T + $plotH }}" stroke="var(--color-status-yellow)" stroke-width="1.5" stroke-dasharray="2 3" />
                    <circle cx="{{ $ax }}" cy="{{ $T + 6 }}" r="7" fill="var(--color-status-yellow)" />
                    <text x="{{ $ax }}" y="{{ $T + 9 }}" text-anchor="middle" font-size="9" font-weight="700" fill="#fff">{{ $n + 1 }}</text>
                    <title>{{ $fmtDate($a['starts_on']) }}: {{ $a['label'] }}</title>
                </g>
            @endforeach
        </svg>
    </div>
    @if ($daily['annotations'] !== [] || $daily['outages'] !== [])
        <ul class="px-5 pb-4 text-xs text-[var(--color-ink-muted)] space-y-1" data-chart-notes>
            @foreach ($daily['annotations'] as $n => $a)
                <li><span class="inline-flex items-center justify-center w-4 h-4 rounded-full bg-[var(--color-status-yellow)] text-white text-[9px] font-bold mr-1">{{ $n + 1 }}</span>
                    <span class="font-data">{{ $fmtDate($a['starts_on']) }}{{ $a['ends_on'] !== $a['starts_on'] ? ' to '.$fmtDate($a['ends_on']) : '' }}</span> · {{ $a['label'] }}</li>
            @endforeach
            @foreach ($daily['outages'] as $o)
                <li><span class="inline-block w-3 h-3 rounded-sm bg-[var(--color-status-red)] opacity-40 mr-1 align-middle"></span>
                    Site down <span class="font-data">{{ $fmtDate($o['down_on']) }}{{ $o['up_on'] && $o['up_on'] !== $o['down_on'] ? ' to '.$fmtDate($o['up_on']) : '' }}{{ $o['up_on'] ? '' : ' (still down)' }}</span></li>
            @endforeach
        </ul>
    @endif
@endif
