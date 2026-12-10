{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    What the document refers to, the same words in every design (BL-067).
--}}
@isset($i['cancels'])<p class="ref">{{ $takeBack ? $t('invoices:document.cancels_credit_note', ['number' => $i['cancels'], 'invoice' => $i['invoice'] ?? '']) : $t($i['kind'] === 'credit_note' ? 'invoices:document.credits' : 'invoices:document.cancels', ['number' => $i['cancels']]) }} ({{ $format->day($i['cancels_date']) }})</p>@endisset
@isset($i['project'])<p class="ref">{{ $t('invoices:document.project') }}: {{ $i['project']['number'] }} {{ $i['project']['name'] }}</p>@endisset
@isset($i['service_report'])<p class="ref">{{ $t('invoices:document.service_report', ['number' => $i['service_report']['label']]) }}</p>@endisset
