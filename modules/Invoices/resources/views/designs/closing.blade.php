{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Legal notices, the reason and the payment request, the same in every design (BL-067).
--}}
@isset($i['counter'])<p>{{ $t('invoices:document.counter_value', ['amount' => $isolate($format->money($i['counter']['gross_minor'], $i['counter']['currency'])), 'rate' => $isolate($decimal($i['counter']['rate'], 0)), 'date' => $format->day($i['counter']['date'])]) }}</p>@endisset
@foreach ($i['notices'] as $notice)<p>{{ $notice }}</p>@endforeach
@isset($i['reason'])<p>{{ $i['reason'] }}</p>@endisset
@if ($i['kind'] === 'invoice' && ! (isset($i['advances']) && $i['gross_minor'] <= 0))<p>{{ $t('invoices:document.pay_until', ['date' => $format->day($i['due_date'])]) }}@isset($i['payment']['days']) {{ $t('invoices:document.terms', ['days' => $i['payment']['days']]) }}@endisset</p>@endif
@if ($i['kind'] === 'invoice' && ! (isset($i['advances']) && $i['gross_minor'] <= 0))@foreach (['remittance', 'late_fee'] as $text)@isset($i['payment'][$text])<p>{!! nl2br(e($i['payment'][$text])) !!}</p>@endisset @endforeach @endif
@if ($i['kind'] === 'invoice' && isset($i['bank_charges']) && ! (isset($i['advances']) && $i['gross_minor'] <= 0))<p>{{ $t('invoices:document.bank_charges.'.$i['bank_charges']) }}</p>@endif
@if (is_string($qr))<div style="margin: 2mm 0 3mm"><img class="payment-qr" src="{{ $qr }}" alt="" style="width: 34mm"><br><span class="small">{{ $t('invoices:document.scan_to_pay') }}</span></div>@endif
@if (is_string($design['outro'] ?? null))<p>{!! nl2br(e($design['outro'])) !!}</p>@endif
