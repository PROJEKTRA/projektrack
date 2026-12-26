<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Models\User;
use Modules\Crm\Contracts\ClientEvent;
use Modules\Crm\Contracts\ClientEvents;

/** Reminders in the history of a client (S-1834). They name invoices and amounts, so both rights are asked for. */
final readonly class ReminderEvents implements ClientEvents
{
    public function module(): string
    {
        return 'dunning';
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! $user->can('dunning.view') || ! $user->can('invoices.view')) {
            return null;
        }

        return array_values(DunningNotice::query()->where('company_id', $companyId)->get(['id', 'invoice_number', 'level_no', 'issued_on', 'total_minor', 'currency', 'created_at'])
            ->map(fn (DunningNotice $n): ClientEvent => new ClientEvent($n->issued_on->toDateString(), (string) $n->created_at?->utc()->toDateTimeString(), 'dunning:client_event.reminded', ['number' => $n->invoice_number, 'level' => $n->level_no], 'dunning.pdf', [$n->id], true, $n->total_minor, $n->currency))->all());
    }
}
