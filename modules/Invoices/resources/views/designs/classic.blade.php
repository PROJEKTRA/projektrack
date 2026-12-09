{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Classic: the look of every invoice issued before there was a choice (BL-067).
--}}
<style>
    body { font-size: 9pt; color: #000d0e; } h1 { font-size: 16pt; color: {{ $textAccent }}; margin: 8mm 0 4mm; } .small { font-size: 7.5pt; color: #444444; } .ref { margin: 0 0 1mm; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 6mm; } th, td { padding: 1.4mm 1.6mm; border-bottom: 0.2mm solid #cccccc; vertical-align: top; text-align: start; } .plain td { border: 0; } .num { text-align: {{ $end }}; white-space: nowrap; }
</style>
@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 14mm; margin-bottom: 4mm"><br>@endif
<p class="small">{{ $i['seller']['name'] }}, {{ $i['seller']['street'] }}, {{ $sellerPlace }}, {{ $country($i['seller']['country']) }}</p>
<p>{{ $i['buyer']['name'] }}<br>{{ $i['buyer']['address']['line1'] }}<br>@if ($i['buyer']['address']['line2']){{ $i['buyer']['address']['line2'] }}<br>@endif{{ $buyerPlace }}@if ($i['buyer']['address']['country_code'] !== $i['seller']['country'])<br>{{ $country($i['buyer']['address']['country_code']) }}@endif @if ($i['buyer']['tax']['tax_number'])<br>{{ $t('invoices:document.tax_number') }}: {{ $i['buyer']['tax']['tax_number'] }}@endif @if ($i['buyer']['tax']['vat_id'])<br>{{ $t('invoices:document.vat_id') }}: {{ $i['buyer']['tax']['vat_id'] }}@endif</p>
<h1>{{ $title }} {{ $i['number'] }}</h1>
<table class="plain">
    <tr><td>{{ $t('invoices:document.issue_date') }}: {{ $format->day($i['issue_date']) }}</td><td>{{ $t('invoices:document.service_period') }}: {{ $format->day($i['service_from']) }} - {{ $format->day($i['service_to']) }}</td><td>{{ $t('invoices:document.customer_number') }}: {{ $i['buyer']['number'] }}</td></tr>
</table>
@include('invoices::designs.references')
<br>
@include('invoices::designs.lines', ['th' => 'background: #eef2f7', 'grand' => ''])
@include('invoices::designs.closing')
<p class="small">
    @if ($i['seller']['tax_number'] !== ''){{ $t('invoices:document.tax_number') }}: {{ $i['seller']['tax_number'] }} @endif
    @if ($i['seller']['vat_id'] !== ''){{ $t('invoices:document.vat_id') }}: {{ $i['seller']['vat_id'] }} @endif
    <br>{{ trim($i['seller']['bank'].' '.$i['seller']['iban'].' '.$i['seller']['bic']) }}<br>{{ $i['seller']['contact'] }}
</p>
