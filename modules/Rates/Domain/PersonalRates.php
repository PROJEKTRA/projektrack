<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Support\Lists;

/** Job roles and rates kept for a person (S-1765, S-1766). The value of booked time rests on them, so they stay. */
final class PersonalRates implements PersonalRecords
{
    public function area(): string
    {
        return 'rates';
    }

    public function export(User $person): array
    {
        $held = UserJobRole::query()->where('user_id', $person->id)->orderBy('valid_from')->get();
        $names = JobRole::query()->whereIn('id', Lists::strings($held->pluck('job_role_id')))->pluck('name', 'id');

        return [
            'job_roles' => array_values($held->map(fn (UserJobRole $h): array => ['role' => $names->get($h->job_role_id), 'from' => $h->valid_from->toDateString(), 'to' => $h->valid_to?->toDateString()])->all()),
            'rates' => array_values(RateRule::query()->where('scope', 'user')->where('scope_id', $person->id)->orderBy('valid_from')->get()->map(fn (RateRule $r): array => ['kind' => $r->kind, 'rate' => $r->rate, 'currency' => $r->currency, 'from' => $r->valid_from->toDateString(), 'to' => $r->valid_to?->toDateString()])->all()),
        ];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person): void {}
}
