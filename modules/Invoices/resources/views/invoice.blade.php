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
    $takeBack = $i['kind'] === 'cancellation' && ($i['cancels_kind'] ?? null) === 'credit_note';
    $title = $takeBack ? $t('invoices:document.credit_note_cancellation') : $t('invoices:document.'.$i['kind']);
    $totalLabel = $i['kind'] === 'credit_note' ? $t('invoices:document.credited_total') : ($i['kind'] === 'cancellation' ? $t($takeBack ? 'invoices:document.credit_note_cancelled_total' : 'invoices:document.cancelled_total') : $t('invoices:document.gross_total'));
    $sellerPlace = trim($i['seller']['postal_code'].' '.$i['seller']['city']);
    $buyerPlace = trim($i['buyer']['address']['postal_code'].' '.$i['buyer']['address']['city']);
@endphp
<div class="design-{{ $layout }}">
@include('invoices::designs.'.$layout)
</div>
