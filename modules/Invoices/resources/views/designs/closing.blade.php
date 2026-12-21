{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Legal notices, the reason and the payment request, the same in every design (BL-067).
--}}
@isset($i['counter'])<p>{{ $t('invoices:document.counter_value', ['amount' => $isolate($format->money($i['counter']['gross_minor'], $i['counter']['currency'])), 'rate' => $isolate($decimal($i['counter']['rate'], 0)), 'date' => $format->day($i['counter']['date'])]) }}</p>@endisset
@isset($i['second_currency']['gross_minor'])<p>{{ $t('invoices:document.'.\Modules\Invoices\Domain\InvoiceDoc::secondCurrencyLabel($i), ['currency' => $isolate($i['second_currency']['currency']), 'rate' => $isolate($decimal($i['second_currency']['rate'], 0)), 'net' => $isolate($format->money($i['second_currency']['net_minor'], $i['second_currency']['currency'])), 'tax' => $isolate($format->money($i['second_currency']['tax_minor'], $i['second_currency']['currency'])), 'gross' => $isolate($format->money($i['second_currency']['gross_minor'], $i['second_currency']['currency']))]) }}</p>@endisset
@foreach ($i['notices'] as $notice)<p>{{ $notice }}</p>@endforeach
@isset($i['reason'])<p>{{ $i['reason'] }}</p>@endisset
@if ($i['kind'] === 'invoice')<p>{{ $t('invoices:document.pay_until', ['date' => $format->day($i['due_date'])]) }}@isset($i['payment']['days']) {{ $t('invoices:document.terms', ['days' => $i['payment']['days']]) }}@endisset</p>@endif
@if ($i['kind'] === 'invoice')@foreach (['remittance', 'late_fee'] as $text)@isset($i['payment'][$text])<p>{!! nl2br(e($i['payment'][$text])) !!}</p>@endisset @endforeach @endif
@if (is_string($design['outro'] ?? null))<p>{!! nl2br(e($design['outro'])) !!}</p>@endif
