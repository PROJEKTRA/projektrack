{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Modern: logo, sender line above the address, the facts beside it, a light
    table, a large total in the brand color and a footer in three columns (BL-067).
--}}
<style>
    body { font-size: 9pt; color: #1f2937; } h1 { font-size: 15pt; color: #111827; margin: 0 0 3mm; } .small { font-size: 7pt; color: #4b5563; } .ref { margin: 0 0 1mm; }
    table { width: 100%; border-collapse: collapse; } th, td { padding: 2mm 1.6mm; vertical-align: top; text-align: start; } .lines { margin: 6mm 0 4mm; } .lines td { border-bottom: 0.2mm solid #e5e7eb; } .plain td { border: 0; padding: 1mm 1.6mm; }
    .num { text-align: {{ $end }}; white-space: nowrap; } .facts td { padding: 0.6mm 0; } .label { color: #4b5563; } .foot td { font-size: 7.5pt; color: #374151; border-top: 0.2mm solid #d1d5db; padding-top: 3mm; }
</style>
<table class="plain"><tr>
    <td style="width: 60%">@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 18mm">@endif</td>
    <td></td>
</tr></table>
<table class="plain" style="margin-top: 6mm"><tr>
    <td style="width: 52%">
        <p class="small"><strong>{{ $bidi($i['seller']['name']) }}</strong><br>{{ $bidi($i['seller']['street']) }} &bull; {{ $bidi($sellerPlace) }}, {{ $bidi($country($i['seller']['country'])) }}</p>
        <p style="margin-top: 3mm"><strong>{{ $bidi($i['buyer']['name']) }}</strong><br>{{ $bidi($i['buyer']['address']['line1']) }}<br>@if ($i['buyer']['address']['line2']){{ $bidi($i['buyer']['address']['line2']) }}<br>@endif{{ $bidi($buyerPlace) }}@if ($i['buyer']['address']['country_code'] !== $i['seller']['country'])<br>{{ $bidi($country($i['buyer']['address']['country_code'])) }}@endif @if ($i['buyer']['tax']['tax_number'])<br>{{ $t('invoices:document.tax_number') }}: {{ $bidi($i['buyer']['tax']['tax_number']) }}@endif @if ($i['buyer']['tax']['vat_id'])<br>{{ $t('invoices:document.vat_id') }}: {{ $bidi($i['buyer']['tax']['vat_id']) }}@endif</p>
    </td>
    <td style="width: 48%">
        <h1>{{ $title }} {{ $bidi($i['number']) }}</h1>
        <table class="facts">
            <tr><td class="label">{{ $t('invoices:document.issue_date') }}</td><td>{{ $format->day($i['issue_date']) }}</td></tr>
            @if ($i['kind'] === 'invoice')<tr><td class="label">{{ $t('invoices:document.due_date') }}</td><td>{{ $format->day($i['due_date']) }}</td></tr>@endif
            <tr><td class="label">{{ $t('invoices:document.service_period') }}</td><td>{{ $format->day($i['service_from']) }} - {{ $format->day($i['service_to']) }}</td></tr>
            <tr><td class="label">{{ $t('invoices:document.customer_number') }}</td><td>{{ $bidi($i['buyer']['number']) }}</td></tr>
        </table>
    </td>
</tr></table>
<div style="margin-top: 3mm">@include('invoices::designs.references')</div>
@include('invoices::designs.lines', ['th' => 'background: #eceef1; color: #111827', 'grand' => "font-size: 16pt; color: {$textAccent}; padding-top: 3mm"])
@include('invoices::designs.closing')
<table class="foot" style="margin-top: 10mm"><tr>
    <td style="width: 36%"><strong>{{ $bidi($i['seller']['name']) }}</strong><br>{{ $bidi($i['seller']['street']) }}<br>{{ $bidi($sellerPlace) }}@if ($i['seller']['vat_id'] !== '')<br>{{ $t('invoices:document.vat_id') }}: {{ $bidi($i['seller']['vat_id']) }}@endif @if ($i['seller']['tax_number'] !== '')<br>{{ $t('invoices:document.tax_number') }}: {{ $bidi($i['seller']['tax_number']) }}@endif @foreach (\Modules\Invoices\Domain\Seller::registry($i['seller'], $t) as $registry)<br>{{ $bidi($registry) }}@endforeach</td>
    <td style="width: 34%">@if ($i['seller']['bank'] !== ''){{ $bidi($i['seller']['bank']) }}<br>@endif @if ($i['seller']['iban'] !== ''){{ $t('invoices:document.iban') }}: {{ $bidi($i['seller']['iban']) }}<br>@endif @if ($i['seller']['bic'] !== ''){{ $t('invoices:document.bic') }}: {{ $bidi($i['seller']['bic']) }}@endif</td>
    <td class="num" style="width: 30%">{{ $bidi($i['seller']['contact']) }}</td>
</tr></table>
