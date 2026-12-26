{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    The issued invoice in the design sealed with it (BL-067). Every design
    prints the same content; only the look differs.
--}}
@php
    $layout ??= 'classic';
    $accent ??= \Modules\Invoices\Domain\Seller::ACCENT;
    $onAccent ??= '#ffffff';
    $textAccent ??= $accent;
    $logo ??= null;
    $qr ??= null;
    $design ??= [];
    $takeBack = $i['kind'] === 'cancellation' && ($i['cancels_kind'] ?? null) === 'credit_note';
    $title = $takeBack ? $t('invoices:document.credit_note_cancellation') : $t($i['kind'] === 'invoice' && ($i['advance'] ?? false) ? 'invoices:document.down_payment' : 'invoices:document.'.$i['kind']);
    $totalLabel = $i['kind'] === 'credit_note' ? $t('invoices:document.credited_total') : ($i['kind'] === 'cancellation' ? $t($takeBack ? 'invoices:document.credit_note_cancelled_total' : 'invoices:document.cancelled_total') : $t('invoices:document.gross_total'));
    $sellerPlace = \App\I18n\UsStates::place($i['seller']['postal_code'], $i['seller']['city'], $i['seller']['region'] ?? null, $i['seller']['country']);
    $buyerPlace = \App\I18n\UsStates::place($i['buyer']['address']['postal_code'], $i['buyer']['address']['city'], $i['buyer']['address']['region'] ?? null, $i['buyer']['address']['country_code']);
@endphp
<div class="design-{{ $layout }}">
@include('invoices::designs.footer')
@if (is_string($design['header_line'] ?? null))<div style="font-size: 7.5pt; color: #374151; text-align: center; margin-bottom: 3mm">{!! implode('<br>', array_map(static fn (string $line): string => (string) $bidi($line), explode("\n", $design['header_line']))) !!}</div>@endif
@include('invoices::designs.'.$layout)
@if (isset($design['size']))<style>body { font-size: {{ $design['size'] === 'small' ? '8' : '10' }}pt; }</style>@endif
</div>
