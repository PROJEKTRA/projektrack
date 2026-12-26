{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    What the document refers to, the same words in every design (BL-067).
--}}
@isset($i['place_of_issue'])<p class="ref">{{ $t('invoices:document.place_of_issue') }}: {{ $bidi($i['place_of_issue']) }}</p>@endisset
@isset($i['fiscal_reference'])<p class="ref">{{ $t('invoices:document.fiscal_number') }}: {{ $bidi($i['fiscal_reference']) }}</p>@endisset
@isset($i['cancels'])<p class="ref">{{ $takeBack ? $t('invoices:document.cancels_credit_note', ['number' => $isolate($i['cancels']), 'invoice' => $isolate($i['invoice'] ?? '')]) : $t($i['kind'] === 'credit_note' ? 'invoices:document.credits' : 'invoices:document.cancels', ['number' => $isolate($i['cancels'])]) }} ({{ $format->day($i['cancels_date']) }})</p>@endisset
@isset($i['po_number'])<p class="ref">{{ $t('invoices:document.po_number') }}: {{ $bidi($i['po_number']) }}</p>@endisset
@isset($i['contract_number'])<p class="ref">{{ $t('invoices:document.contract_number') }}: {{ $bidi($i['contract_number']) }}</p>@endisset
@isset($i['ship_to'])<p class="ref">{{ $t('invoices:document.ship_to') }}: {{ $bidi(implode(', ', array_filter([$i['ship_to']['line1'], $i['ship_to']['line2'] ?? null, \App\I18n\UsStates::place($i['ship_to']['postal_code'] ?? null, $i['ship_to']['city'], $i['ship_to']['region'] ?? null, $i['ship_to']['country_code'])]))) }}</p>@endisset
@isset($i['project'])<p class="ref">{{ $t('invoices:document.project') }}: {{ $bidi($i['project']['number']) }} {{ $bidi($i['project']['name']) }}</p>@endisset
@isset($i['service_report'])<p class="ref">{{ $t('invoices:document.service_report', ['number' => $isolate($i['service_report']['label'])]) }}</p>@endisset
@if(isset($i['replaces']) && $i['kind'] === 'invoice')<p class="ref">{{ $t('invoices:document.replaces', ['number' => $isolate($i['replaces'])]) }} ({{ $format->day($i['replaces_date']) }})</p>@endif
@isset($i['exchange'])<p class="ref">{{ $t('invoices:document.exchange_rate', ['from' => $isolate($i['exchange']['from']), 'rate' => $isolate($decimal($i['exchange']['rate'], 0)), 'to' => $isolate($i['exchange']['to']), 'date' => $format->day($i['exchange']['date'])]) }}</p>@endisset
@foreach ($i['fields'] ?? [] as $field)@if ($field['print'])<p class="ref">{{ $field['label'] }}: {{ $bidi($field['text']) }}</p>@endif @endforeach
