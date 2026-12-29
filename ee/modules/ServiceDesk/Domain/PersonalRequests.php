<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;

/** What a person wrote to or as a customer. Names are read from the account, so they go with it; the conversation stays. */
final class PersonalRequests implements PersonalRecords
{
    public function area(): string
    {
        return 'servicedesk';
    }

    public function export(User $person): array
    {
        return [
            'requests' => array_values(ServiceRequest::query()->where('requester_id', $person->id)->orderBy('number')->get()->map(fn (ServiceRequest $r): array => ['number' => $r->label(), 'at' => $r->arrived_at->toIso8601ZuluString(), 'subject' => $r->subject, 'answers' => array_map(fn (array $a): array => ['question' => $a['label'], 'answer' => $a['value']], $r->answers ?? [])])->all()),
            'messages' => array_values(ServiceMessage::query()->where('author_id', $person->id)->orderBy('id')->get()->map(fn (ServiceMessage $m): array => ['at' => $m->written_at->toIso8601ZuluString(), 'text' => $m->body])->all()),
            'accounts' => array_values(PortalAccount::query()->where('user_id', $person->id)->orderBy('id')->get()->map(fn (PortalAccount $a): array => ['company_id' => $a->company_id, 'invited_at' => $a->invited_at->toIso8601ZuluString(), 'confirmed_at' => $a->confirmed_at?->toIso8601ZuluString(), 'closed_at' => $a->closed_at?->toIso8601ZuluString()])->all()),
        ];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void {}
}
