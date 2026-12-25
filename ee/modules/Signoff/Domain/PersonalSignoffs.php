<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;

/** What a person did with the approval of a report (S-1765, S-1766). Evidence: it stays as it was signed. */
final class PersonalSignoffs implements PersonalRecords
{
    public function area(): string
    {
        return 'signoff';
    }

    public function export(User $person): array
    {
        return ['approvals' => array_values(SignoffEvent::query()->where('user_id', $person->id)->orderBy('id')->get()->map(fn (SignoffEvent $e): array => ['at' => $e->occurred_at->toIso8601ZuluString(), 'what' => $e->kind, 'name' => $e->name, 'text' => $e->comment])->all())];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person): void {}
}
