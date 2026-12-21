{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Custom: logo and address where the company chooses them, the facts on the
    other side of the address, seller data in a footer (BL-067).
--}}
@php
    // The PDF library does not know "start" for blocks and images.
    $start = $end === 'right' ? 'left' : 'right';
    $logoAt = ['center' => 'center', 'end' => $end][$design['logo_position'] ?? ''] ?? $start;
    $logoHeight = ['small' => 10, 'large' => 24][$design['logo_size'] ?? ''] ?? 16;
    $blocks = ($design['address_position'] ?? null) === 'end' ? ['facts', 'address'] : ['address', 'facts'];
@endphp
<style>
    body { font-size: 9pt; color: #1f2937; } h1 { font-size: 15pt; color: {{ $textAccent }}; margin: 0 0 3mm; } .small { font-size: 7pt; color: #4b5563; } .ref { margin: 0 0 1mm; }
    table { width: 100%; border-collapse: collapse; } th, td { padding: 2mm 1.6mm; vertical-align: top; text-align: start; } .lines { margin: 6mm 0 4mm; } .lines td { border-bottom: 0.2mm solid #e5e7eb; } .plain td { border: 0; padding: 1mm 1.6mm; }
    .num { text-align: {{ $end }}; white-space: nowrap; } .facts td { padding: 0.6mm 0; } .label { color: #4b5563; } .foot td { font-size: 7.5pt; color: #374151; border-top: 0.2mm solid #d1d5db; padding-top: 3mm; }
</style>
@if (is_string($logo))<div style="text-align: {{ $logoAt }}"><img src="{{ $logo }}" alt="" style="height: {{ $logoHeight }}mm"></div>@endif
<table class="plain" style="margin-top: 6mm"><tr>
@foreach ($blocks as $block)
@if ($block === 'address')
<td style="width: 52%">
    <p class="small"><strong>{{ $bidi($i['seller']['name']) }}</strong><br>{{ $bidi($i['seller']['street']) }} &bull; {{ $bidi($sellerPlace) }}, {{ $bidi($country($i['seller']['country'])) }}</p>
    <p style="margin-top: 3mm"><strong>{{ $bidi($i['buyer']['name']) }}</strong><br>{{ $bidi($i['buyer']['address']['line1']) }}<br>@if ($i['buyer']['address']['line2']){{ $bidi($i['buyer']['address']['line2']) }}<br>@endif{{ $bidi($buyerPlace) }}@if ($i['buyer']['address']['country_code'] !== $i['seller']['country'])<br>{{ $bidi($country($i['buyer']['address']['country_code'])) }}@endif @if ($i['buyer']['tax']['tax_number'])<br>{{ $t('invoices:document.tax_number') }}: {{ $bidi($i['buyer']['tax']['tax_number']) }}@endif @if ($i['buyer']['tax']['vat_id'])<br>{{ $t('invoices:document.vat_id') }}: {{ $bidi($i['buyer']['tax']['vat_id']) }}@endif</p>
</td>
@else
<td style="width: 48%">
    <table class="facts">
        <tr><td class="label">{{ $t('invoices:document.issue_date') }}</td><td>{{ $format->day($i['issue_date']) }}</td></tr>
        @if ($i['kind'] === 'invoice')<tr><td class="label">{{ $t('invoices:document.due_date') }}</td><td>{{ $format->day($i['due_date']) }}</td></tr>@endif
        <tr><td class="label">{{ $t('invoices:document.service_period') }}</td><td>{{ $format->day($i['service_from']) }} - {{ $format->day($i['service_to']) }}</td></tr>
        <tr><td class="label">{{ $t('invoices:document.customer_number') }}</td><td>{{ $bidi($i['buyer']['number']) }}</td></tr>
    </table>
</td>
@endif
@endforeach
</tr></table>
<h1 style="margin-top: 6mm">{{ $title }} {{ $bidi($i['number']) }}</h1>
@include('invoices::designs.references')
@include('invoices::designs.lines', ['th' => "background: {$accent}; color: {$onAccent}", 'grand' => "font-size: 13pt; color: {$textAccent}; padding-top: 3mm"])
@include('invoices::designs.closing')
<table class="foot" style="margin-top: 10mm"><tr>
    <td style="width: 36%"><strong>{{ $bidi($i['seller']['name']) }}</strong><br>{{ $bidi($i['seller']['street']) }}<br>{{ $bidi($sellerPlace) }}@if ($i['seller']['vat_id'] !== '')<br>{{ $t('invoices:document.vat_id') }}: {{ $bidi($i['seller']['vat_id']) }}@endif @if ($i['seller']['tax_number'] !== '')<br>{{ $t('invoices:document.tax_number') }}: {{ $bidi($i['seller']['tax_number']) }}@endif @foreach (\Modules\Invoices\Domain\Seller::registry($i['seller'], $t) as $registry)<br>{{ $bidi($registry) }}@endforeach</td>
    <td style="width: 34%">@if ($i['seller']['bank'] !== ''){{ $bidi($i['seller']['bank']) }}<br>@endif @if ($i['seller']['iban'] !== ''){{ $t('invoices:document.iban') }}: {{ $bidi($i['seller']['iban']) }}<br>@endif @if ($i['seller']['bic'] !== ''){{ $t('invoices:document.bic') }}: {{ $bidi($i['seller']['bic']) }}@endif</td>
    <td class="num" style="width: 30%">{{ $bidi($i['seller']['contact']) }}</td>
</tr></table>
