{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    The cash report of a month (S-1733): opening balance, entries, closing balance.
--}}
<style>
    body { font-size: 9pt; color: #1f2937; } h1 { font-size: 16pt; margin: 0 0 1mm; } .small { font-size: 7.5pt; color: #4b5563; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 6mm; } th, td { padding: 1.4mm; vertical-align: top; text-align: start; border-bottom: 0.2mm solid #d1d5db; } th { background: #f3f4f6; } .num { text-align: {{ $end }}; white-space: nowrap; }
</style>
<h1>{{ $t('bank:cash.report_title', ['month' => $report['month']]) }}</h1>
<p>{{ $bidi($report['company']) }}, {{ $report['currency'] }}</p>
<table>
    <thead>
        <tr>
            <th>{{ $t('bank:cash.col.number') }}</th><th>{{ $t('bank:cash.col.day') }}</th><th>{{ $t('bank:cash.col.description') }}</th>
            <th class="num">{{ $t('bank:cash.col.in') }}</th><th class="num">{{ $t('bank:cash.col.out') }}</th><th class="num">{{ $t('bank:cash.col.balance') }}</th>
        </tr>
    </thead>
    <tbody>
        <tr><td></td><td></td><td><strong>{{ $t('bank:cash.opening') }}</strong></td><td></td><td></td><td class="num">{{ $format->money($report['opening_minor'], $report['currency']) }}</td></tr>
    @foreach ($report['entries'] as $entry)
        <tr>
            <td>{{ $bidi($entry['number']) }}</td>
            <td>{{ $format->day($entry['day']) }}</td>
            <td>{{ $bidi($entry['description']) }}@if ($entry['reference'] !== null)<br><span class="small">{{ $t('bank:cash.col.document_no') }}: {{ $bidi($entry['reference']) }}</span>@endif @if ($entry['reverses'] !== null)<br><span class="small">{{ $t('bank:cash.reversal_of', ['number' => $isolate($entry['reverses'])]) }}: {{ $bidi($entry['reason']) }}</span>@endif</td>
            <td class="num">@if ($entry['amount_minor'] > 0){{ $format->money($entry['amount_minor'], $report['currency']) }}@endif</td>
            <td class="num">@if ($entry['amount_minor'] < 0){{ $format->money(-$entry['amount_minor'], $report['currency']) }}@endif</td>
            <td class="num">{{ $format->money($entry['balance_minor'], $report['currency']) }}</td>
        </tr>
    @endforeach
        <tr><td></td><td></td><td><strong>{{ $t('bank:cash.closing') }}</strong></td><td></td><td></td><td class="num"><strong>{{ $format->money($report['closing_minor'], $report['currency']) }}</strong></td></tr>
    </tbody>
</table>
@if ($report['hash'] !== null)<p class="small">{{ $t('bank:cash.hash') }}: <bdi>{{ $report['hash'] }}</bdi></p>@endif
