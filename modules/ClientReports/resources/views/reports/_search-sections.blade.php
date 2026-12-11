{{-- The SEO and Analytics sections of the preview page (also the PDF and the
     public report view). Same data and wording as both email parts. --}}
@php
    $fmt = \Modules\ClientReports\Support\SearchReportFormat::class;
    $seo = $data['seo'] ?? [];
    $ga = $data['analytics'] ?? [];
    $toneClass = fn (?string $tone) => match ($tone) {
        'up' => 'text-emerald-600',
        'down' => 'text-red-600',
        default => 'text-slate-500',
    };
@endphp

{{-- Section: SEO --}}
@if ($sections['seo'])
    <div class="space-y-4">
        <div class="flex items-center justify-between border-b border-slate-200 pb-2">
            <h2 class="text-lg font-bold text-slate-900 flex items-center gap-2">
                <i class="fa-solid fa-magnifying-glass-chart text-violet-600"></i> SEO
            </h2>
            <span class="text-xs font-semibold text-slate-500">Google Search, {{ $fmt::month($seo['month'] ?? null, 'F Y') }}</span>
        </div>
        <p class="text-xs text-slate-500">How your site showed up in Google Search this month, compared with {{ $fmt::month($seo['previous_month'] ?? null, 'F') }}.</p>

        @if (! empty($seo['has_search']))
            @php
                $tiles = [
                    ['Clicks from Google', $fmt::number($seo['clicks']['value']), $fmt::change($seo['clicks'])],
                    ['Times shown in Google', $fmt::number($seo['impressions']['value']), $fmt::change($seo['impressions'])],
                    ['Click-through rate', $fmt::percent($seo['ctr']['value'], 2), $fmt::change($seo['ctr'], absolute: true)],
                    ['Average position', $fmt::number($seo['position']['value'], 1), $fmt::change($seo['position'], lowerIsBetter: true, absolute: true)],
                ];
            @endphp
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-center">
                @foreach ($tiles as [$label, $value, $change])
                    <div class="border border-slate-100 rounded-lg p-3 bg-slate-50">
                        <div class="text-sm font-bold text-slate-900">{{ $value }}</div>
                        <div class="text-[11px] text-slate-500">{{ $label }}</div>
                        @if ($change['text'] !== null)
                            <div class="text-[11px] font-semibold {{ $toneClass($change['tone']) }}">{{ $change['text'] }} vs last month</div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        @if (! empty($seo['keywords']['rows']))
            @php $ks = $seo['keywords']['summary']; @endphp
            <div>
                <h3 class="text-sm font-bold text-slate-900 mb-1">Keyword rankings</h3>
                <p class="text-xs text-slate-500 mb-2">{{ $ks['tracked'] }} tracked {{ \Illuminate\Support\Str::plural('keyword', $ks['tracked']) }}: {{ $ks['top3'] }} in the top 3, {{ $ks['top10'] }} on page one. {{ $ks['improved'] }} moved up and {{ $ks['declined'] }} moved down since last month.</p>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 border-b border-slate-200">
                            <th class="py-2 pr-2">Keyword</th>
                            <th class="py-2 px-2 text-right">Position</th>
                            <th class="py-2 pl-2 text-right">Change</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($seo['keywords']['rows'] as $row)
                            @php $move = $fmt::keywordMove($row); @endphp
                            <tr class="border-b border-slate-100">
                                <td class="py-2 pr-2 text-slate-800">
                                    {{ $row['keyword'] }}
                                    @if ($row['place'])
                                        <span class="text-xs text-slate-400"> · {{ \Illuminate\Support\Str::before($row['place'], ',') }}</span>
                                    @endif
                                </td>
                                <td class="py-2 px-2 text-right font-semibold text-slate-900">{{ $fmt::position($row['position']) }}</td>
                                <td class="py-2 pl-2 text-right text-xs font-semibold {{ $toneClass($move['tone']) }}">{{ $move['text'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if (! empty($seo['top_queries']))
            <div>
                <h3 class="text-sm font-bold text-slate-900 mb-2">Top searches that found your site</h3>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 border-b border-slate-200">
                            <th class="py-2 pr-2">Search</th>
                            <th class="py-2 px-2 text-right">Clicks</th>
                            <th class="py-2 pl-2 text-right">Shown</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($seo['top_queries'] as $row)
                            <tr class="border-b border-slate-100">
                                <td class="py-2 pr-2 text-slate-800">{{ $row['query'] }}</td>
                                <td class="py-2 px-2 text-right font-semibold text-slate-900">{{ number_format($row['clicks']) }}</td>
                                <td class="py-2 pl-2 text-right text-slate-600">{{ number_format($row['impressions']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($isOperatorPreview && ($seo['data_state'] ?? null) === 'provisional')
            <p class="no-print text-xs text-amber-700">Search Console is still filling in this month; the numbers may rise slightly once it's final.</p>
        @endif
    </div>
@elseif (isset($hiddenNotes['seo']))
    @include('client-reports::reports._hidden-note', ['note' => $hiddenNotes['seo']])
@endif

{{-- Section: Google Analytics --}}
@if ($sections['analytics'])
    <div class="space-y-4">
        <div class="flex items-center justify-between border-b border-slate-200 pb-2">
            <h2 class="text-lg font-bold text-slate-900 flex items-center gap-2">
                <i class="fa-solid fa-chart-column text-violet-600"></i> Google Analytics
            </h2>
            <span class="text-xs font-semibold text-slate-500">{{ $fmt::number($ga['sessions']['value'] ?? null) }} visits in {{ $fmt::month($ga['month'] ?? null, 'F') }}</span>
        </div>
        <p class="text-xs text-slate-500">Visits to your site from Google Analytics, and where they came from.</p>

        @if ($fmt::hasTrend($ga['trend'] ?? []))
            <div class="border border-slate-100 rounded-lg p-4 bg-slate-50">
                <div class="text-xs font-semibold text-slate-600 mb-3">Visits from Google Search, last 12 months</div>
                <div class="flex items-end gap-1" style="height: 140px;">
                    @foreach ($fmt::bars($ga['trend']) as $bar)
                        <div class="flex-1 flex flex-col items-center justify-end h-full">
                            @if ($bar['value'] !== null)
                                <div class="text-[10px] text-slate-500 mb-1">{{ number_format($bar['value']) }}</div>
                                <div class="w-full rounded-t" style="height: {{ $bar['height'] }}%; background-color: {{ $loop->last ? $primaryColor : '#c4b5fd' }};"></div>
                            @endif
                        </div>
                    @endforeach
                </div>
                <div class="flex gap-1 mt-1">
                    @foreach ($fmt::bars($ga['trend']) as $bar)
                        <div class="flex-1 text-center text-[10px] text-slate-500">{{ $bar['label'] }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        @php
            $tiles = [
                ['All visits', $fmt::number($ga['sessions']['value'] ?? null), $fmt::change(['change_pct' => $ga['sessions']['previous_change_pct'] ?? null])],
                ['From Google Search', $fmt::number($ga['organic_sessions']['value']), $fmt::change($ga['organic_sessions'])],
                ['Engaged search visits', $fmt::percent($ga['organic_engagement_rate']['value']), $fmt::change($ga['organic_engagement_rate'], absolute: true)],
                ['From AI assistants', $fmt::number($ga['ai_assistant_sessions']['value']), $fmt::change($ga['ai_assistant_sessions'])],
            ];
        @endphp
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-center">
            @foreach ($tiles as [$label, $value, $change])
                <div class="border border-slate-100 rounded-lg p-3 bg-slate-50">
                    <div class="text-sm font-bold text-slate-900">{{ $value }}</div>
                    <div class="text-[11px] text-slate-500">{{ $label }}</div>
                    @if ($change['text'] !== null)
                        <div class="text-[11px] font-semibold {{ $toneClass($change['tone']) }}">{{ $change['text'] }} vs last month</div>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
            @if (! empty($ga['channels']))
                <div>
                    <h3 class="text-sm font-bold text-slate-900 mb-2">Where visits came from</h3>
                    <table class="w-full text-sm">
                        <tbody>
                            @foreach ($ga['channels'] as $c)
                                <tr class="border-b border-slate-100">
                                    <td class="py-2 pr-2 text-slate-800">{{ $c['channel'] }}</td>
                                    <td class="py-2 pl-2 text-right font-semibold text-slate-900">{{ number_format($c['sessions']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if (! empty($ga['key_events']))
                <div>
                    <h3 class="text-sm font-bold text-slate-900 mb-2">Leads and key actions</h3>
                    <table class="w-full text-sm">
                        <tbody>
                            @foreach ($ga['key_events'] as $e)
                                <tr class="border-b border-slate-100">
                                    <td class="py-2 pr-2 text-slate-800">{{ $fmt::eventLabel($e['event']) }}</td>
                                    <td class="py-2 pl-2 text-right font-semibold text-slate-900">{{ $fmt::number($e['value']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if (! empty($ga['top_pages']))
            <div>
                <h3 class="text-sm font-bold text-slate-900 mb-2">Top pages from Google Search</h3>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 border-b border-slate-200">
                            <th class="py-2 pr-2">Page</th>
                            <th class="py-2 pl-2 text-right">Clicks</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ga['top_pages'] as $row)
                            <tr class="border-b border-slate-100">
                                <td class="py-2 pr-2 text-slate-800 break-all">{{ $row['path'] }}</td>
                                <td class="py-2 pl-2 text-right font-semibold text-slate-900">{{ number_format($row['clicks']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@elseif (isset($hiddenNotes['analytics']))
    @include('client-reports::reports._hidden-note', ['note' => $hiddenNotes['analytics']])
@endif
