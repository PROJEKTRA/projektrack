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
<p class="small">{{ $bidi($i['seller']['name']) }}, {{ $bidi($i['seller']['street']) }}, {{ $bidi($sellerPlace) }}, {{ $bidi($country($i['seller']['country'])) }}</p>
<p>{{ $bidi($i['buyer']['name']) }}<br>{{ $bidi($i['buyer']['address']['line1']) }}<br>@if ($i['buyer']['address']['line2']){{ $bidi($i['buyer']['address']['line2']) }}<br>@endif{{ $bidi($buyerPlace) }}@if ($i['buyer']['address']['country_code'] !== $i['seller']['country'])<br>{{ $bidi($country($i['buyer']['address']['country_code'])) }}@endif @if ($i['buyer']['tax']['tax_number'])<br>{{ $t('invoices:document.tax_number') }}: {{ $bidi($i['buyer']['tax']['tax_number']) }}@endif @if ($i['buyer']['tax']['vat_id'])<br>{{ $t('invoices:document.vat_id') }}: {{ $bidi($i['buyer']['tax']['vat_id']) }}@endif</p>
<h1>{{ $title }} {{ $bidi($i['number']) }}</h1>
<table class="plain">
    <tr><td>{{ $t('invoices:document.issue_date') }}: {{ $format->day($i['issue_date']) }}</td><td>{{ $t('invoices:document.service_period') }}: {{ $format->day($i['service_from']) }} - {{ $format->day($i['service_to']) }}</td><td>{{ $t('invoices:document.customer_number') }}: {{ $bidi($i['buyer']['number']) }}</td></tr>
</table>
@include('invoices::designs.references')
<br>
@include('invoices::designs.lines', ['th' => 'background: #eef2f7', 'grand' => ''])
@include('invoices::designs.closing')
<p class="small">
    @if ($i['seller']['tax_number'] !== ''){{ $t('invoices:document.tax_number') }}: {{ $bidi($i['seller']['tax_number']) }} @endif
    @if ($i['seller']['vat_id'] !== ''){{ $t('invoices:document.vat_id') }}: {{ $bidi($i['seller']['vat_id']) }} @endif
    @foreach (\Modules\Invoices\Domain\Seller::registry($i['seller'], $t) as $registry){{ $bidi($registry) }} @endforeach
    <br>{{ $bidi($i['seller']['bank']) }} {{ $bidi($i['seller']['iban']) }} {{ $bidi($i['seller']['bic']) }}<br>{{ $bidi($i['seller']['contact']) }}
</p>
