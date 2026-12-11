{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    The lines and totals of every design (BL-067); only the look is passed in.
--}}
<table class="lines">
    <thead><tr><th style="{{ $th }}">{{ $t('invoices:document.position') }}</th><th style="{{ $th }}">{{ $t('invoices:document.description') }}</th><th class="num" style="{{ $th }}">{{ $t('invoices:document.quantity') }}</th><th class="num" style="{{ $th }}">{{ $t('invoices:document.unit_price') }}</th><th class="num" style="{{ $th }}">{{ $t('invoices:document.tax_rate') }}</th><th class="num" style="{{ $th }}">{{ $t('invoices:document.net') }}</th></tr></thead>
    <tbody>
    @foreach ($i['lines'] as $line)
        <tr><td>{{ $bidi($line['position']) }}</td><td>{{ $bidi($line['description']) }}</td><td class="num">{{ $bidi($line['minutes'] !== null ? $hours($line['minutes']) : $decimal($line['quantity'], 0)) }} {{ $t('invoices:unit.'.$line['unit']) }}</td><td class="num">{{ $bidi($decimal($line['unit_price'])) }}</td><td class="num">{{ $decimal(\App\Domain\Money\Amount::percent($line['rate_ppm']), 0) }} %</td><td class="num">{{ $bidi($format->money($line['net_minor'], $i['currency'])) }}</td></tr>
    @endforeach
    </tbody>
</table>
<table class="plain" style="page-break-inside: avoid">
    <tr><td style="width: 40%"></td><td class="num">{{ $t('invoices:document.net_total') }}</td><td class="num">{{ $bidi($format->money($i['net_minor'], $i['currency'])) }}</td></tr>
    @foreach ($i['groups'] as $group)
        <tr><td></td><td class="num">{{ $t('invoices:document.tax_on', ['rate' => $decimal(\App\Domain\Money\Amount::percent($group['rate_ppm']), 0), 'net' => $format->money($group['net_minor'], $i['currency'])]) }}</td><td class="num">{{ $bidi($format->money($group['tax_minor'], $i['currency'])) }}</td></tr>
        @if (count($group['parts'] ?? []) > 1)@foreach ($group['parts'] as $part)<tr><td></td><td class="num small">{{ $bidi($part['name']) }} {{ $decimal(\App\Domain\Money\Amount::percent($part['rate_ppm']), 0) }} %</td><td class="num small">{{ $bidi($format->money($part['tax_minor'], $i['currency'])) }}</td></tr>@endforeach @endif
    @endforeach
    <tr><td></td><td class="num" style="{{ $grand }}"><strong>{{ $totalLabel }}</strong></td><td class="num" style="{{ $grand }}"><strong>{{ $bidi($format->money($i['gross_minor'], $i['currency'])) }}</strong></td></tr>
</table>
