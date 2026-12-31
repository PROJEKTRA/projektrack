<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;

/** Hours that were planned for a person (S-1926). They stay in the plan of the project; the name goes with the account. */
final class PersonalPlans implements PersonalRecords
{
    public function area(): string
    {
        return 'planning';
    }

    public function export(User $person): array
    {
        return ['planned_hours' => array_values(Allocation::query()->where('user_id', $person->id)->with('package')->orderBy('start_date')->orderBy('id')->get()->map(fn (Allocation $a): array => [
            'work_package' => $a->package->name, 'from' => $a->start_date->toDateString(), 'to' => $a->end_date->toDateString(), 'minutes' => $a->minutes, 'tentative' => $a->tentative,
        ])->all())];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void {}
}
