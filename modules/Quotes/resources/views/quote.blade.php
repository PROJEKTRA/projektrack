{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    A quote for the customer (S-0997), never with costs.
--}}
@php
    $money = fn (int $minor) => $bidi($format->money($minor, $q['currency']));
    $percent = fn (int $ppm) => $decimal(\App\Domain\Money\Amount::percent($ppm), 0).' %';
    $place = fn (array $a) => \App\I18n\UsStates::place($a['postal_code'] ?? null, $a['city'], $a['region'] ?? null, $a['country_code'] ?? $a['country'] ?? '');
@endphp
<style>
    body { font-size: 9pt; color: #1f2937; } h1 { font-size: 16pt; color: {{ $q['colors']['text_accent'] }}; margin: 6mm 0 1mm; } .small { font-size: 7.5pt; color: #4b5563; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 5mm; } th, td { padding: 1.6mm; vertical-align: top; text-align: start; } .lines th { background: {{ $q['colors']['accent'] }}; color: {{ $q['colors']['on_accent'] }}; } .lines td { border-bottom: 0.2mm solid #d1d5db; } .num { text-align: {{ $end }}; white-space: nowrap; } .grand { font-size: 12pt; font-weight: bold; }
</style>
@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 14mm; margin-bottom: 4mm"><br>@endif
<p class="small">{{ $bidi($q['seller']['name']) }}, {{ $bidi($q['seller']['street']) }}, {{ $bidi($place($q['seller'])) }}, {{ $bidi($country($q['seller']['country'])) }}</p>
<p>{{ $bidi($q['buyer']['name']) }}@if ($q['buyer']['address'])<br>{{ $bidi($q['buyer']['address']['line1']) }}@if ($q['buyer']['address']['line2'])<br>{{ $bidi($q['buyer']['address']['line2']) }}@endif<br>{{ $bidi($place($q['buyer']['address'])) }}<br>{{ $bidi($country($q['buyer']['address']['country_code'])) }}@endif</p>
<h1>{{ $t('quotes:document.quote') }} {{ $bidi($q['number']) }} v{{ $q['version'] }}</h1>
<p><strong>{{ $bidi($q['title']) }}</strong></p>
@if ($draft)<p><strong>{{ $t('quotes:document.draft') }}</strong></p>@endif
<p>{{ $t('quotes:document.date') }}: {{ $format->day($q['date']) }}<br>{{ $t('quotes:document.valid_until') }}: {{ $format->day($q['valid_until']) }}<br>{{ $t('quotes:document.customer_number') }}: {{ $bidi($q['buyer']['number']) }}</p>
@if ($q['intro'])<p>{!! nl2br(e($q['intro'])) !!}</p>@endif
@foreach (['included', 'optional', 'alternative'] as $choice)
    @php($rows = array_values(array_filter($q['lines'], fn (array $l): bool => $l['choice'] === $choice)))
    @continue($rows === [])
    @if ($choice !== 'included')<p><strong>{{ $t("quotes:document.{$choice}") }}</strong><br><span class="small">{{ $t('quotes:document.not_in_total') }}</span></p>@endif
    <table class="lines">
        <thead><tr><th>{{ $t('quotes:document.position') }}</th><th>{{ $t('quotes:document.description') }}</th><th class="num">{{ $t('quotes:document.quantity') }}</th><th class="num">{{ $t('quotes:document.unit_price') }}</th><th class="num">{{ $t('quotes:document.amount') }}</th></tr></thead>
        <tbody>
        @foreach ($rows as $line)
            <tr><td>{{ $line['position'] }}</td><td>{!! nl2br(e($line['description'])) !!}@if (($line['replaces'] ?? null) !== null)<br><span class="small">{{ $t('quotes:document.replaces', ['position' => (string) $line['replaces']]) }}</span>@endif @if ($line['discount_ppm'] > 0)<br><span class="small">{{ $t('quotes:document.discount', ['percent' => $percent($line['discount_ppm'])]) }}</span>@endif</td><td class="num">{{ $bidi($decimal($line['quantity'], 0)) }} {{ $t('invoices:unit.'.$line['unit']) }}</td><td class="num">{{ $bidi($decimal($line['unit_price'])) }}</td><td class="num">{{ $money($line['net_minor']) }}</td></tr>
        @endforeach
        </tbody>
    </table>
@endforeach
<table style="page-break-inside: avoid">
    @if ($q['discount_minor'] !== 0)
        <tr><td style="width: 40%"></td><td class="num">{{ $t('quotes:document.subtotal') }}</td><td class="num">{{ $money($q['subtotal_minor']) }}</td></tr>
        <tr><td></td><td class="num">{{ $t('quotes:document.discount', ['percent' => $percent($q['discount_ppm'])]) }}</td><td class="num">{{ $money(-$q['discount_minor']) }}</td></tr>
    @endif
    <tr><td style="width: 40%"></td><td class="num {{ $q['gross_minor'] === null ? 'grand' : '' }}">{{ $t('quotes:document.net_total') }}</td><td class="num {{ $q['gross_minor'] === null ? 'grand' : '' }}">{{ $money($q['net_minor']) }}</td></tr>
    @if ($q['gross_minor'] !== null)
        @foreach ($q['groups'] as $group)
            <tr><td></td><td class="num">{{ $t('quotes:document.tax_on', ['rate' => $percent($group['rate_ppm']), 'net' => $format->money($group['net_minor'], $q['currency'])]) }}</td><td class="num">{{ $money($group['tax_minor']) }}</td></tr>
        @endforeach
        <tr><td></td><td class="num grand">{{ $t('quotes:document.gross_total') }}</td><td class="num grand">{{ $money($q['gross_minor']) }}</td></tr>
    @endif
</table>
@if ($q['gross_minor'] === null)<p>{{ $t('quotes:document.plus_tax') }}</p>@endif
@foreach ($q['notices'] as $notice)<p>{{ $notice }}</p>@endforeach
@if ($q['closing'])<p>{!! nl2br(e($q['closing'])) !!}</p>@endif
<p class="small">{{ $bidi(implode(' | ', array_filter([$q['seller']['contact'], $q['seller']['tax_number'] === '' ? '' : $t('quotes:document.tax_number').': '.$q['seller']['tax_number'], $q['seller']['vat_id'] === '' ? '' : $t('quotes:document.vat_id').': '.$q['seller']['vat_id'], ...\Modules\Quotes\Domain\QuoteDoc::registry($q['seller'], $t)]))) }}</p>
