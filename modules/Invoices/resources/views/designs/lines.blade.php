{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    The lines and totals of every design (BL-067); only the look is passed in.
--}}
@php
    $columns = \Modules\Invoices\Domain\InvoiceDesign::columns($design['columns'] ?? null);
    $numbers = ['quantity', 'unit_price', 'tax_rate', 'net'];
    // With down payments the sums are of the whole, and what was paid before comes off them (S-1823).
    $whole = $i['before_advances'] ?? $i;
@endphp
@if (is_string($design['intro'] ?? null))<p>{!! nl2br(e($design['intro'])) !!}</p>@endif
<table class="lines">
    <thead><tr>@foreach ($columns as $column)<th @class(['num' => in_array($column, $numbers, true)]) style="{{ $th }}">{{ $t('invoices:document.'.$column) }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach ($i['lines'] as $line)
        <tr>@foreach ($columns as $column)@if ($column === 'position')<td>{{ $bidi($line['position']) }}</td>@elseif ($column === 'description')<td>{{ $bidi($line['description']) }}@if ($line['discount_ppm'] ?? 0) ({{ $t('invoices:document.line_discount', ['percent' => $decimal(\App\Domain\Money\Amount::percent($line['discount_ppm']), 0)]) }})@endif</td>@elseif ($column === 'quantity')<td class="num">{{ $bidi($line['minutes'] !== null ? $hours($line['minutes']) : $decimal($line['quantity'], 0)) }} {{ $t('invoices:unit.'.$line['unit']) }}</td>@elseif ($column === 'unit_price')<td class="num">{{ $bidi($decimal($line['unit_price'])) }}</td>@elseif ($column === 'tax_rate')<td class="num">{{ $decimal(\App\Domain\Money\Amount::percent($line['rate_ppm']), 0) }} %</td>@else<td class="num">{{ $bidi($format->money($line['net_minor'], $i['currency'])) }}</td>@endif @endforeach</tr>
    @endforeach
    </tbody>
</table>
<table class="plain" style="page-break-inside: avoid">
    @if ($i['discount_minor'] ?? 0)
        <tr><td></td><td class="num">{{ $t('invoices:document.subtotal') }}</td><td class="num">{{ $bidi($format->money($i['subtotal_minor'], $i['currency'])) }}</td></tr>
        <tr><td></td><td class="num">{{ $t('invoices:document.discount', ['percent' => $decimal(\App\Domain\Money\Amount::percent($i['discount_ppm']), 0)]) }}</td><td class="num">{{ $bidi($format->money(-$i['discount_minor'], $i['currency'])) }}</td></tr>
    @endif
    <tr><td style="width: 40%"></td><td class="num">{{ $t('invoices:document.net_total') }}</td><td class="num">{{ $bidi($format->money($whole['net_minor'], $i['currency'])) }}</td></tr>
    @foreach ($whole['groups'] as $group)
        <tr><td></td><td class="num">{{ $t('invoices:document.tax_on', ['rate' => $decimal(\App\Domain\Money\Amount::percent($group['rate_ppm']), 0), 'net' => $format->money($group['net_minor'], $i['currency'])]) }}</td><td class="num">{{ $bidi($format->money($group['tax_minor'], $i['currency'])) }}</td></tr>
        @if (count($group['parts'] ?? []) > 1)@foreach ($group['parts'] as $part)<tr><td></td><td class="num small">{{ $bidi($part['name']) }} {{ $decimal(\App\Domain\Money\Amount::percent($part['rate_ppm']), 0) }} %</td><td class="num small">{{ $bidi($format->money($part['tax_minor'], $i['currency'])) }}</td></tr>@endforeach @endif
    @endforeach
    @isset($i['before_advances'])
        <tr><td></td><td class="num"><strong>{{ $t('invoices:document.whole_total') }}</strong></td><td class="num"><strong>{{ $bidi($format->money($whole['gross_minor'], $i['currency'])) }}</strong></td></tr>
        @foreach ($i['advances'] as $advance)
            <tr><td></td><td class="num">{{ $t('invoices:document.advance_less', ['number' => $isolate($advance['number']), 'date' => $format->day($advance['date'])]) }}</td><td class="num">{{ $bidi($format->money(-$advance['gross_minor'], $i['currency'])) }}</td></tr>
            <tr><td></td><td class="num small">{{ $t('invoices:document.advance_tax', ['net' => $isolate($format->money($advance['net_minor'], $i['currency'])), 'tax' => $isolate($format->money($advance['tax_minor'], $i['currency']))]) }}</td><td></td></tr>
        @endforeach
    @endisset
    <tr><td></td><td class="num" style="{{ $grand }}"><strong>{{ isset($i['before_advances']) && $i['kind'] === 'invoice' ? $t('invoices:document.to_pay') : $totalLabel }}</strong></td><td class="num" style="{{ $grand }}"><strong>{{ $bidi($format->money($i['gross_minor'], $i['currency'])) }}</strong></td></tr>
</table>
