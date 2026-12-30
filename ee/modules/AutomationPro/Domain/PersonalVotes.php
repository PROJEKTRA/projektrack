<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Models\User;
use App\Privacy\Mentions;
use App\Privacy\PersonalRecords;
use Illuminate\Database\Eloquent\Builder;

/** Answers of a person to approvals of rules (S-1765, S-1766). They stay without the name. */
final class PersonalVotes implements PersonalRecords
{
    public function area(): string
    {
        return 'approvals';
    }

    public function export(User $person): array
    {
        return ['answers' => array_values(Vote::query()->where(fn (Builder $q) => $q->where('user_id', $person->id)->orWhere('decided_by', $person->id))->orderBy('id')->get()->map(fn (Vote $v): array => ['approved' => $v->approved, 'text' => $v->comment, 'at' => $v->decided_at?->toIso8601ZuluString(), ...($v->decided_by === null ? [] : ['by_deputy' => $v->decided_by !== $person->id, 'as_deputy' => $v->decided_by === $person->id])])->all())];
    }

    public function open(User $person): array
    {
        return [];
    }

    /** The question itself can name the person, such as the one about an absence. */
    public function forget(User $person, string $former): void
    {
        Approval::query()->lazyById(200)
            ->filter(fn (Approval $a): bool => Mentions::in("{$a->subject}\n{$a->detail}", $person))
            ->each(fn (Approval $a) => $a->update(['subject' => Mentions::replace($a->subject, $person, $former), 'detail' => $a->detail === null ? null : Mentions::replace($a->detail, $person, $former)]));
    }
}
