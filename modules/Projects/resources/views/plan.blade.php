{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
<style>
    body { font-size: 8pt; color: #000d0e; } h1 { font-size: 14pt; color: #0e285c; margin: 0 0 3mm; }
    table { border-collapse: collapse; } td, th { padding: 0; } th { font-weight: normal; text-align: start; font-size: 7pt; border-bottom: 0.2mm solid #999999; }
    .name { height: {{ $row }}mm; font-size: 7.5pt; overflow: hidden; border-bottom: 0.1mm solid #eeeeee; white-space: nowrap; vertical-align: middle; }
</style>
@foreach ($sheets as $sheet)
    @if (! $loop->first)<pagebreak />@endif
    <h1>{{ $t('projects:plan.title') }}: {{ $bidi($name) }}</h1>
    <table style="width: {{ $labels + $chart }}mm">
        <tr>
            <td style="width: {{ $labels }}mm; vertical-align: top">
                <table style="width: {{ $labels }}mm; table-layout: fixed">
                    <tr><th style="height: 5mm">{{ $t('projects:field.name') }}</th></tr>
                    @foreach ($sheet['rows'] as $line)
                        <tr><td class="name">{!! str_repeat('&nbsp;&nbsp;', $line['depth']) !!}{{ $bidi(trim($line['item']['code'].' '.Str::limit($line['item']['name'], 44 - 2 * $line['depth']))) }}</td></tr>
                    @endforeach
                </table>
            </td>
            <td style="width: {{ $chart }}mm; vertical-align: top">
                <table style="width: {{ $chart }}mm; table-layout: fixed">
                    <tr>@foreach ($months as $month)<th style="height: 5mm; width: {{ $month['share'] }}%">{{ $bidi($month['label']) }}</th>@endforeach</tr>
                </table>
                <div style="line-height: 0">{!! $sheet['svg'] !!}</div>
            </td>
        </tr>
    </table>
@endforeach
<p style="font-size: 7pt; color: #4a5a63">{{ $t('projects:plan.as_of', ['day' => $isolate($format->day($today))]) }}</p>
