{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    The company data at the foot of every page, fixed there and never part of the text that flows
    (owner, 22.12.2026). The same in every design.
--}}
@php
    // The PDF library fills words in braces inside a footer: the company data bring none of their own.
    $plain = fn (mixed $v): mixed => is_string($v) ? str_replace(['{', '}'], '', $v) : $v;
    $seller = array_map($plain, $i['seller']);
    $place = $plain($sellerPlace);
@endphp
<htmlpagefooter name="company">
<table style="width: 100%; border-collapse: collapse; font-size: 7pt; color: #374151; border-top: 0.2mm solid #d1d5db">
<tr>
<td style="width: 34%; vertical-align: top; text-align: start; padding-top: 2mm"><strong>{{ $bidi($seller['name']) }}</strong><br>{{ $bidi($seller['street']) }}<br>@if ($place !== ''){{ $bidi($place) }}, @endif{{ $bidi($country($seller['country'])) }}@if ($seller['contact'] !== '')<br>{{ $bidi($seller['contact']) }}@endif</td>
<td style="width: 30%; vertical-align: top; text-align: start; padding-top: 2mm">@if ($seller['tax_number'] !== ''){{ $t('invoices:document.tax_number') }}: {{ $bidi($seller['tax_number']) }}<br>@endif @if ($seller['vat_id'] !== ''){{ $t('invoices:document.vat_id') }}: {{ $bidi($seller['vat_id']) }}<br>@endif @foreach (\Modules\Invoices\Domain\Seller::registry($seller, $t) as $registry){{ $bidi($registry) }}<br>@endforeach</td>
<td style="width: 36%; vertical-align: top; text-align: start; padding-top: 2mm">@if ($seller['bank'] !== ''){{ $t('invoices:document.bank') }}: {{ $bidi($seller['bank']) }}<br>@endif @if ($seller['iban'] !== ''){{ $t('invoices:document.iban') }}: {{ $bidi($seller['iban']) }}<br>@endif @if ($seller['bic'] !== ''){{ $t('invoices:document.bic') }}: {{ $bidi($seller['bic']) }}@endif</td>
</tr>
</table>
@if (is_string($design['footer_line'] ?? null))<div style="text-align: center; font-size: 7pt; color: #374151; margin-top: 1mm">{!! implode('<br>', array_map(static fn (string $line): string => (string) $bidi($line), explode("\n", $design['footer_line']))) !!}</div>@endif
<div style="text-align: center; font-size: 7pt; color: #6b7280">{PAGENO} / {nbpg}</div>
</htmlpagefooter>
<sethtmlpagefooter name="company" value="on" show-this-page="1" />
