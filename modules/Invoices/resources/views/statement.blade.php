{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    The statement of account of a customer (PRD-US-03).
--}}
<style>
    body { font-size: 9pt; color: #1f2937; } h1 { font-size: 15pt; color: {{ $colors['text_accent'] }}; margin: 6mm 0 2mm; } .small { font-size: 7.5pt; color: #4b5563; }
    table { width: 100%; border-collapse: collapse; margin-top: 4mm; } th, td { padding: 1.6mm; border-bottom: 0.2mm solid #e5e7eb; text-align: start; } .num { text-align: {{ $end }}; white-space: nowrap; }
</style>
@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 14mm"><br>@endif
<p class="small">{{ $bidi($seller['name']) }}, {{ $bidi($seller['street']) }}, {{ $bidi(\App\I18n\UsStates::place($seller['postal_code'], $seller['city'], $seller['region'], $seller['country'])) }}</p>
<p>{{ $bidi($buyer['name']) }}@if ($buyer['address'] !== null)<br>{{ $bidi($buyer['address']['line1']) }}<br>{{ $bidi(\App\I18n\UsStates::place($buyer['address']['postal_code'], $buyer['address']['city'], $buyer['address']['region'], $buyer['address']['country_code'])) }}@endif</p>
<h1>{{ $t('invoices:statement.title') }}</h1>
<p>{{ $t('invoices:document.customer_number') }}: {{ $bidi($buyer['number']) }} | {{ $format->day($from) }} - {{ $format->day($to) }}</p>
@forelse ($accounts as $account)
<table>
    <thead><tr><th>{{ $t('invoices:statement.date') }}</th><th>{{ $t('invoices:statement.document') }}</th><th>{{ $t('invoices:document.due_date') }}</th><th class="num">{{ $t('invoices:statement.amount') }}</th><th class="num">{{ $t('invoices:statement.balance') }}</th></tr></thead>
    <tbody>
    <tr><td>{{ $format->day($from) }}</td><td colspan="3">{{ $t('invoices:statement.opening') }}</td><td class="num">{{ $bidi($format->money($account['opening_minor'], $account['currency'])) }}</td></tr>
    @foreach ($account['entries'] as $entry)
        <tr><td>{{ $format->day($entry['date']) }}</td><td>{{ $t('invoices:accounting.type.'.$entry['type']) }} {{ $bidi($entry['number']) }}</td><td>{{ $entry['due_date'] === null ? '' : $format->day($entry['due_date']) }}</td><td class="num">{{ $bidi($format->money($entry['amount_minor'], $account['currency'])) }}</td><td class="num">{{ $bidi($format->money($entry['balance_minor'], $account['currency'])) }}</td></tr>
    @endforeach
    <tr><td></td><td colspan="3"><strong>{{ $t('invoices:statement.closing') }}</strong></td><td class="num"><strong>{{ $bidi($format->money($account['closing_minor'], $account['currency'])) }}</strong></td></tr>
    </tbody>
</table>
@empty
<p>{{ $t('invoices:statement.empty') }}</p>
@endforelse
<p class="small">{{ $bidi($seller['bank']) }} {{ $bidi($seller['iban']) }} {{ $bidi($seller['bic']) }}<br>{{ $bidi($seller['contact']) }}</p>
