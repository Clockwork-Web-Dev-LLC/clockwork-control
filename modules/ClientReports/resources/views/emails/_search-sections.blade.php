{{-- SEO and Google Analytics in the HTML email: tables and inline styles only,
     so they hold up in Gmail and Outlook. Same data as the preview page. --}}
@php
    $fmt = \Modules\ClientReports\Support\SearchReportFormat::class;
    $seo = $data['seo'] ?? [];
    $ga = $data['analytics'] ?? [];
    $toneColor = fn (?string $tone) => match ($tone) { 'up' => $good, 'down' => $bad, default => $muted };
    $cell = 'padding:8px 0; border-bottom:1px solid '.$line.';';
@endphp

@if ($sections['seo'])
    <tr><td style="padding:28px 32px 0 32px;">
        <div style="font-size:17px; font-weight:800; color:{{ $ink }}; border-bottom:2px solid {{ $primary }}; padding-bottom:8px;">SEO</div>
        <p style="margin:10px 0 12px 0; font-size:13px; line-height:1.6; color:{{ $muted }};">How your site showed up in Google Search in {{ $fmt::month($seo['month'] ?? null, 'F') }}, compared with {{ $fmt::month($seo['previous_month'] ?? null, 'F') }}.</p>

        @if (! empty($seo['has_search']))
            @php
                $tiles = [
                    ['Clicks', $fmt::number($seo['clicks']['value']), $fmt::change($seo['clicks'])],
                    ['Shown', $fmt::number($seo['impressions']['value']), $fmt::change($seo['impressions'])],
                    ['Click rate', $fmt::percent($seo['ctr']['value'], 2), $fmt::change($seo['ctr'], absolute: true)],
                    ['Avg. position', $fmt::number($seo['position']['value'], 1), $fmt::change($seo['position'], lowerIsBetter: true, absolute: true)],
                ];
            @endphp
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
                @foreach ($tiles as [$label, $value, $change])
                    <td width="25%" valign="top" style="padding:0 {{ $loop->last ? '0' : '6px' }} 0 0;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
                            <td align="center" style="background:{{ $soft }}; border:1px solid {{ $line }}; border-radius:10px; padding:12px 4px;">
                                <div style="font-size:18px; font-weight:800; color:{{ $ink }};">{{ $value }}</div>
                                <div style="font-size:11px; color:{{ $muted }}; margin-top:2px;">{{ $label }}</div>
                                @if ($change['text'] !== null)
                                    <div style="font-size:11px; font-weight:700; color:{{ $toneColor($change['tone']) }}; margin-top:2px;">{{ $change['text'] }}</div>
                                @endif
                            </td>
                        </tr></table>
                    </td>
                @endforeach
            </tr></table>
        @endif

        @if (! empty($seo['keywords']['rows']))
            @php $ks = $seo['keywords']['summary']; @endphp
            <div style="font-size:14px; font-weight:800; color:{{ $ink }}; margin-top:18px;">Keyword rankings</div>
            <p style="margin:4px 0 0 0; font-size:13px; line-height:1.6; color:{{ $muted }};">{{ $ks['top3'] }} of {{ $ks['tracked'] }} tracked keywords are in the top 3 and {{ $ks['top10'] }} are on page one. {{ $ks['improved'] }} moved up and {{ $ks['declined'] }} moved down.</p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:14px; margin-top:6px;">
                <tr>
                    <td style="{{ $cell }} font-size:11px; color:{{ $muted }}; text-transform:uppercase;">Keyword</td>
                    <td align="right" style="{{ $cell }} font-size:11px; color:{{ $muted }}; text-transform:uppercase;">Position</td>
                    <td align="right" style="{{ $cell }} font-size:11px; color:{{ $muted }}; text-transform:uppercase;">Change</td>
                </tr>
                @foreach ($seo['keywords']['rows'] as $row)
                    @php $move = $fmt::keywordMove($row); @endphp
                    <tr>
                        <td style="{{ $cell }} color:#334155;">{{ $row['keyword'] }}</td>
                        <td align="right" style="{{ $cell }} font-weight:700; color:{{ $ink }};">{{ $fmt::position($row['position']) }}</td>
                        <td align="right" style="{{ $cell }} font-size:12px; font-weight:700; color:{{ $toneColor($move['tone']) }};">{{ $move['text'] }}</td>
                    </tr>
                @endforeach
            </table>
        @endif

        @if (! empty($seo['top_queries']))
            <div style="font-size:14px; font-weight:800; color:{{ $ink }}; margin-top:18px;">Top searches that found your site</div>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:14px; margin-top:6px;">
                @foreach (array_slice($seo['top_queries'], 0, 5) as $row)
                    <tr>
                        <td style="{{ $cell }} color:#334155;">{{ $row['query'] }}</td>
                        <td align="right" style="{{ $cell }} font-weight:700; color:{{ $ink }};">{{ number_format($row['clicks']) }} {{ \Illuminate\Support\Str::plural('click', $row['clicks']) }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    </td></tr>
@endif

@if ($sections['analytics'])
    <tr><td style="padding:28px 32px 0 32px;">
        <div style="font-size:17px; font-weight:800; color:{{ $ink }}; border-bottom:2px solid {{ $primary }}; padding-bottom:8px;">Google Analytics</div>
        <p style="margin:10px 0 12px 0; font-size:13px; line-height:1.6; color:{{ $muted }};"><strong style="color:{{ $ink }};">{{ $fmt::number($ga['sessions']['value'] ?? null) }}</strong> visits to your site in {{ $fmt::month($ga['month'] ?? null, 'F') }}@if (($ga['sessions']['previous_change_pct'] ?? null) !== null), {{ $fmt::change(['change_pct' => $ga['sessions']['previous_change_pct']])['text'] }} on last month @endif.</p>

        @if ($fmt::hasTrend($ga['trend'] ?? []))
            @php $bars = $fmt::bars($ga['trend']); @endphp
            <div style="font-size:12px; font-weight:700; color:{{ $muted }}; margin-bottom:6px;">Visits from Google Search, last 12 months</div>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:{{ $soft }}; border:1px solid {{ $line }}; border-radius:10px;">
                <tr>
                    @foreach ($bars as $bar)
                        <td valign="bottom" align="center" width="{{ (int) floor(100 / count($bars)) }}%" style="padding:12px 2px 0 2px; height:110px;">
                            @if ($bar['value'] !== null)
                                <div style="font-size:9px; color:{{ $muted }};">{{ number_format($bar['value']) }}</div>
                                <div style="height:{{ max(2, (int) round($bar['height'] * 0.9)) }}px; background:{{ $loop->last ? $primary : '#c4b5fd' }}; border-radius:3px 3px 0 0; line-height:1px; font-size:1px;">&nbsp;</div>
                            @endif
                        </td>
                    @endforeach
                </tr>
                <tr>
                    @foreach ($bars as $bar)
                        <td align="center" style="padding:4px 2px 8px 2px; font-size:10px; color:{{ $muted }};">{{ $bar['label'] }}</td>
                    @endforeach
                </tr>
            </table>
        @endif

        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:14px; margin-top:10px;">
            <tr><td style="{{ $cell }} color:#334155;">Visits from Google Search</td><td align="right" style="{{ $cell }} font-weight:700; color:{{ $ink }};">{{ $fmt::number($ga['organic_sessions']['value']) }}</td></tr>
            <tr><td style="{{ $cell }} color:#334155;">Engaged search visits</td><td align="right" style="{{ $cell }} font-weight:700; color:{{ $ink }};">{{ $fmt::percent($ga['organic_engagement_rate']['value']) }}</td></tr>
            <tr><td style="{{ $cell }} color:#334155;">Visits from AI assistants</td><td align="right" style="{{ $cell }} font-weight:700; color:{{ $ink }};">{{ $fmt::number($ga['ai_assistant_sessions']['value']) }}</td></tr>
            @foreach ($ga['key_events'] ?? [] as $e)
                <tr><td style="{{ $cell }} color:#334155;">{{ $fmt::eventLabel($e['event']) }}</td><td align="right" style="{{ $cell }} font-weight:700; color:{{ $ink }};">{{ $fmt::number($e['value']) }}</td></tr>
            @endforeach
        </table>

        @if (! empty($ga['top_pages']))
            <div style="font-size:14px; font-weight:800; color:{{ $ink }}; margin-top:18px;">Top pages from Google Search</div>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="font-size:14px; margin-top:6px;">
                @foreach (array_slice($ga['top_pages'], 0, 5) as $row)
                    <tr>
                        <td style="{{ $cell }} color:#334155; word-break:break-all;">{{ $row['path'] }}</td>
                        <td align="right" style="{{ $cell }} font-weight:700; color:{{ $ink }};">{{ number_format($row['clicks']) }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    </td></tr>
@endif
