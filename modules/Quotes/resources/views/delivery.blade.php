{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    A delivery note (S-1731): what was handed over, never a price.
--}}
@php
    $place = fn (array $a) => \App\I18n\UsStates::place($a['postal_code'] ?? null, $a['city'], $a['region'] ?? null, $a['country_code'] ?? $a['country'] ?? '');
@endphp
<style>
    body { font-size: 9pt; color: #1f2937; } h1 { font-size: 16pt; color: {{ $q['colors']['text_accent'] }}; margin: 6mm 0 1mm; } .small { font-size: 7.5pt; color: #4b5563; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 12mm; } th, td { padding: 1.6mm; vertical-align: top; text-align: start; } .lines th { background: {{ $q['colors']['accent'] }}; color: {{ $q['colors']['on_accent'] }}; } .lines td { border-bottom: 0.2mm solid #d1d5db; } .num { text-align: {{ $end }}; white-space: nowrap; }
</style>
@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 14mm; margin-bottom: 4mm"><br>@endif
<p class="small">{{ $bidi($q['seller']['name']) }}, {{ $bidi($q['seller']['street']) }}, {{ $bidi($place($q['seller'])) }}, {{ $bidi($country($q['seller']['country'])) }}</p>
<p>{{ $bidi($q['buyer']['name']) }}@if ($q['buyer']['address'])<br>{{ $bidi($q['buyer']['address']['line1']) }}@if ($q['buyer']['address']['line2'])<br>{{ $bidi($q['buyer']['address']['line2']) }}@endif<br>{{ $bidi($place($q['buyer']['address'])) }}<br>{{ $bidi($country($q['buyer']['address']['country_code'])) }}@endif</p>
<h1>{{ $t('quotes:document.delivery') }} {{ $bidi($q['number']) }}</h1>
<p><strong>{{ $bidi($q['title']) }}</strong></p>
@if ($cancelled)<p><strong>{{ $t('quotes:delivery.cancelled') }}</strong></p>@endif
<p>{{ $t('quotes:document.date') }}: {{ $format->day($q['date']) }}<br>{{ $t('quotes:document.delivery_of', ['number' => $q['quote_number']]) }}<br>{{ $t('quotes:document.customer_number') }}: {{ $bidi($q['buyer']['number']) }}</p>
<table class="lines">
    <thead><tr><th>{{ $t('quotes:document.position') }}</th><th>{{ $t('quotes:document.description') }}</th><th class="num">{{ $t('quotes:document.quantity') }}</th><th>{{ $t('quotes:document.unit') }}</th></tr></thead>
    <tbody>
    @foreach ($q['lines'] as $line)
        <tr><td>{{ $line['position'] }}</td><td>{!! nl2br(e($line['description'])) !!}</td><td class="num">{{ $decimal($line['quantity'], 0) }}</td><td>{{ $t("invoices:unit.{$line['unit']}") }}</td></tr>
    @endforeach
    </tbody>
</table>
<p>{{ $t('quotes:document.delivery_received') }}: ______________________________</p>
