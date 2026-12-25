<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;

/** Calls of AI by a person (S-1765, S-1766): use and cost, never the text, which is not stored. */
final class PersonalCalls implements PersonalRecords
{
    public function area(): string
    {
        return 'ai';
    }

    public function export(User $person): array
    {
        return ['calls' => array_values(AiRequest::query()->where('user_id', $person->id)->orderBy('id')->get()->map(fn (AiRequest $r): array => ['at' => $r->created_at->toIso8601ZuluString(), 'use' => $r->use_case, 'kinds_of_data' => $r->categories, 'state' => $r->status, 'taken_over' => $r->accepted])->all())];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void {}
}
