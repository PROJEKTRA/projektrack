<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Authorization\UserType;
use App\Models\User;
use App\Privacy\PersonalRecords;
use Illuminate\Database\Eloquent\Builder;

/** Answers of a person to approvals of rules (S-1765, S-1766). They stay without the name. */
final readonly class PersonalVotes implements PersonalRecords
{
    public function __construct(private ContactQuestions $questions) {}

    public function area(): string
    {
        return 'approvals';
    }

    public function export(User $person): array
    {
        return ['answers' => array_values(Vote::query()->where(fn (Builder $q) => $q->where('user_id', $person->id)->orWhere('decided_by', $person->id))->orderBy('id')->get()->map(fn (Vote $v): array => ['approved' => $v->approved, 'text' => $v->comment, 'at' => $v->decided_at?->toIso8601ZuluString(), ...($v->decided_by === null ? [] : ['by_deputy' => $v->decided_by !== $person->id, 'as_deputy' => $v->decided_by === $person->id])])->all()), ...($person->user_type === UserType::Portal ? $this->questions->export(mb_strtolower($person->email)) : [])];
    }

    public function open(User $person): array
    {
        return [];
    }

    /** The question itself can name the person, such as the one about an absence. */
    public function forget(User $person, string $former): void
    {
        ApprovalsNamingContacts::replace($person, $former);
        // An account of the portal answers as a contact (S-2000).
        $person->user_type === UserType::Portal && $this->questions->forget(mb_strtolower($person->email));
    }
}
