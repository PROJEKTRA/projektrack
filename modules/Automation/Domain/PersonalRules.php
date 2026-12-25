<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;

/** Rules a person owns (S-1765, S-1766). A rule of somebody who left does not run; it stays for the next owner. */
final class PersonalRules implements PersonalRecords
{
    public function area(): string
    {
        return 'automation';
    }

    public function export(User $person): array
    {
        return ['rules' => array_values(Rule::query()->where('owner_id', $person->id)->orderBy('id')->get()->map(fn (Rule $r): array => ['name' => $r->name, 'on' => $r->trigger, 'switched_on' => $r->enabled, 'created' => $r->created_at?->toIso8601ZuluString()])->all())];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person): void {}
}
