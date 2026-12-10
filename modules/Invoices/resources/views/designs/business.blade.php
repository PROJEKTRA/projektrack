{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Business: logo and title on one line, seller, customer and invoice details
    in three columns, a table head in the brand color, the total in a band and
    a closing line (BL-067).
--}}
<style>
    body { font-size: 9pt; color: #1f2937; } h1 { font-size: 18pt; color: #111827; margin: 0; } .small { font-size: 7.5pt; color: #6b7280; } .ref { margin: 0 0 1mm; }
    table { width: 100%; border-collapse: collapse; } th, td { padding: 2mm 1.8mm; vertical-align: top; text-align: start; } .lines { margin: 4mm 0; } .lines td { border: 0.2mm solid #d1d5db; } .plain td { border: 0; padding: 1mm 1.8mm; }
    .num { text-align: {{ $end }}; white-space: nowrap; } .head { border-bottom: 0.5mm solid #111827; margin-bottom: 6mm; } .head td { padding-bottom: 4mm; }
    .col td { width: 33%; padding: 2mm 0 0; padding-{{ $end }}: 3mm; } .col td.heading { padding-top: 0; }
    .closing { font-size: 7.5pt; color: #6b7280; text-align: center; border-top: 0.2mm solid #d1d5db; padding-top: 2mm; margin-top: 8mm; }
</style>
<table class="head"><tr>
    <td style="width: 55%">@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 14mm">@endif</td>
    <td class="num"><h1>{{ $title }}</h1><span class="small">{{ $i['number'] }}</span></td>
</tr></table>
<table class="col"><tr>
    @foreach (['seller', 'customer', 'details'] as $heading)<td class="heading"><div style="font-size: 8.5pt; font-weight: bold; color: {{ $textAccent }}; border-bottom: 0.4mm solid {{ $accent }}; padding-bottom: 1mm">{{ $t('invoices:document.'.$heading) }}</div></td>@endforeach
</tr><tr>
    <td>
        <strong>{{ $i['seller']['name'] }}</strong><br>{{ $i['seller']['street'] }}<br>{{ $sellerPlace }}<br>{{ $country($i['seller']['country']) }}
        @if ($i['seller']['tax_number'] !== '')<br><br>{{ $t('invoices:document.tax_number') }}: {{ $i['seller']['tax_number'] }}@endif
        @if ($i['seller']['vat_id'] !== '')<br>{{ $t('invoices:document.vat_id') }}: {{ $i['seller']['vat_id'] }}@endif
        <br><br>{{ $i['seller']['contact'] }}
        <br>@if ($i['seller']['bank'] !== '')<br>{{ $t('invoices:document.bank') }}: {{ $i['seller']['bank'] }}@endif @if ($i['seller']['iban'] !== '')<br>{{ $t('invoices:document.iban') }}: {{ $i['seller']['iban'] }}@endif @if ($i['seller']['bic'] !== '')<br>{{ $t('invoices:document.bic') }}: {{ $i['seller']['bic'] }}@endif
    </td>
    <td>
        <strong>{{ $i['buyer']['name'] }}</strong><br>{{ $i['buyer']['address']['line1'] }}<br>@if ($i['buyer']['address']['line2']){{ $i['buyer']['address']['line2'] }}<br>@endif{{ $buyerPlace }}<br>{{ $country($i['buyer']['address']['country_code']) }}
        @if ($i['buyer']['tax']['tax_number'])<br><br>{{ $t('invoices:document.tax_number') }}: {{ $i['buyer']['tax']['tax_number'] }}@endif
        @if ($i['buyer']['tax']['vat_id'])<br>{{ $t('invoices:document.vat_id') }}: {{ $i['buyer']['tax']['vat_id'] }}@endif
    </td>
    <td>
        {{ $title }} {{ $i['number'] }}<br>
        {{ $t('invoices:document.issue_date') }}: {{ $format->day($i['issue_date']) }}<br>
        @if ($i['kind'] === 'invoice'){{ $t('invoices:document.due_date') }}: {{ $format->day($i['due_date']) }}<br>@endif
        {{ $t('invoices:document.service_period') }}: {{ $format->day($i['service_from']) }} - {{ $format->day($i['service_to']) }}<br>
        {{ $t('invoices:document.customer_number') }}: {{ $i['buyer']['number'] }}
    </td>
</tr></table>
<div style="margin-top: 5mm">@include('invoices::designs.references')</div>
@include('invoices::designs.lines', ['th' => "background: {$accent}; color: {$onAccent}", 'grand' => 'background: #e8eef7; font-size: 12pt'])
@include('invoices::designs.closing')
<p class="closing">{{ $i['seller']['name'] }} &bull; {{ $i['seller']['street'] }}, {{ $sellerPlace }}, {{ $country($i['seller']['country']) }}</p>
