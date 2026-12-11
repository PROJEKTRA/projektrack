{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.

    A reminder for an overdue invoice (PRD-INV-17).
--}}
@php
    $money = fn (int $minor) => $bidi($format->money($minor, $n['currency']));
    $percent = fn (int $ppm) => $decimal(\Modules\Dunning\Http\DunningController::percent($ppm), 0).' %';
    $place = fn (array $a) => \App\I18n\UsStates::place($a['postal_code'] ?? null, $a['city'], $a['region'] ?? null, $a['country_code'] ?? $a['country'] ?? '');
    $bank = array_filter([$n['seller']['bank'], $n['seller']['iban'], $n['seller']['bic']]);
@endphp
<style>
    body { font-size: 9.5pt; color: #1f2937; } h1 { font-size: 16pt; color: {{ $n['colors']['text_accent'] }}; margin: 6mm 0 3mm; } .small { font-size: 7.5pt; color: #4b5563; }
    table { width: 100%; border-collapse: collapse; margin: 5mm 0; } th, td { padding: 1.6mm; vertical-align: top; text-align: start; } .lines th { background: {{ $n['colors']['accent'] }}; color: {{ $n['colors']['on_accent'] }}; } .lines td { border-bottom: 0.2mm solid #d1d5db; } .num { text-align: {{ $end }}; white-space: nowrap; } .grand { font-size: 12pt; font-weight: bold; }
</style>
@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 14mm; margin-bottom: 4mm"><br>@endif
<p class="small">{{ $bidi($n['seller']['name']) }}, {{ $bidi($n['seller']['street']) }}, {{ $bidi($place($n['seller'])) }}, {{ $bidi($country($n['seller']['country'])) }}</p>
<p>{{ $bidi($n['buyer']['name']) }}@if ($n['buyer']['address'])<br>{{ $bidi($n['buyer']['address']['line1']) }}@if ($n['buyer']['address']['line2'])<br>{{ $bidi($n['buyer']['address']['line2']) }}@endif<br>{{ $bidi($place($n['buyer']['address'])) }}<br>{{ $bidi($country($n['buyer']['address']['country_code'])) }}@endif</p>
<h1>{{ $n['title'] }}</h1>
<p>{{ $t('dunning:document.date') }}: {{ $format->day($n['date']) }}<br>{{ $t('dunning:document.customer_number') }}: {{ $bidi($n['buyer']['number']) }}</p>
<p>{!! nl2br(e($n['text'])) !!}</p>
<table class="lines">
    <thead><tr><th>{{ $t('dunning:document.invoice') }}</th><th>{{ $t('dunning:document.issue_date') }}</th><th>{{ $t('dunning:document.due_date') }}</th><th class="num">{{ $t('dunning:document.overdue_days') }}</th><th class="num">{{ $t('dunning:document.gross') }}</th><th class="num">{{ $t('dunning:document.open') }}</th></tr></thead>
    <tbody><tr><td>{{ $bidi($n['number']) }}</td><td>{{ $format->day($n['issue_date']) }}</td><td>{{ $format->day($n['due_date']) }}</td><td class="num">{{ $n['overdue_days'] }}</td><td class="num">{{ $money($n['gross_minor']) }}</td><td class="num">{{ $money($n['open_minor']) }}</td></tr></tbody>
</table>
<table style="page-break-inside: avoid">
    @if ($n['interest_minor'] !== 0)<tr><td style="width: 35%"></td><td class="num">{{ $t('dunning:document.interest', ['percent' => $percent($n['interest_ppm']), 'days' => (string) $n['overdue_days']]) }}</td><td class="num">{{ $money($n['interest_minor']) }}</td></tr>@endif
    @if ($n['earlier_minor'] !== 0)<tr><td style="width: 35%"></td><td class="num">{{ $t('dunning:document.earlier_fees') }}</td><td class="num">{{ $money($n['earlier_minor']) }}</td></tr>@endif
    @if ($n['fee_minor'] !== 0)<tr><td style="width: 35%"></td><td class="num">{{ $t('dunning:document.fee') }}</td><td class="num">{{ $money($n['fee_minor']) }}</td></tr>@endif
    <tr><td style="width: 35%"></td><td class="num grand">{{ $t('dunning:document.total') }}</td><td class="num grand">{{ $money($n['total_minor']) }}</td></tr>
</table>
<p><strong>{{ $t('dunning:document.pay_until', ['date' => $format->day($n['pay_until'])]) }}</strong></p>
@if ($bank !== [])<p>{{ $t('dunning:document.bank') }}: {{ $bidi(implode(', ', $bank)) }}<br>{{ $t('dunning:document.reference') }}: {{ $bidi($n['number']) }}</p>@endif
<p>{{ $t('dunning:document.already_paid') }}</p>
<p class="small">{{ $bidi($n['seller']['contact']) }}</p>
