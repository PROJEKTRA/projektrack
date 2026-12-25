<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use App\Support\Lists;

/** Reminders sent to an address (S-1783). To whom a reminder went is proof and stays. */
final class ContactReminders implements ContactRecords
{
    public function area(): string
    {
        return 'reminders';
    }

    public function label(): string
    {
        return __('dunning:title');
    }

    public function export(string $email): array
    {
        $sent = OneAddress::rows(DunningDelivery::query(), 'recipient', $email);
        $notices = DunningNotice::query()->whereIn('id', Lists::strings($sent->pluck('dunning_notice_id')))->get()->keyBy('id');

        return ['sent' => array_values($sent->map(fn (DunningDelivery $d): array => ['invoice' => $notices->get($d->dunning_notice_id)?->invoice_number, 'issued_on' => $notices->get($d->dunning_notice_id)?->issued_on->toDateString(), 'status' => $d->status])->all())];
    }

    public function forget(string $email): void {}
}
