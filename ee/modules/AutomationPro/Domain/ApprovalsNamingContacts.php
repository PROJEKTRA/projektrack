<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Models\User;
use App\Privacy\ContactMentions;
use App\Privacy\Mentions;
use App\Privacy\MentionsContacts;
use Illuminate\Support\LazyCollection;

/** Questions of rules that name a contact of a client (S-1783). */
final readonly class ApprovalsNamingContacts implements MentionsContacts
{
    public function __construct(private ContactMentions $mentions) {}

    public function area(): string
    {
        return 'approvals';
    }

    public function label(): string
    {
        return __('automation_pro:approvals.title');
    }

    /** Times and outcomes only: the texts tell of others too. */
    public function export(string $email): array
    {
        return ['approvals' => array_values(self::naming($this->mentions->of($email))->map(fn (Approval $a): array => ['at' => $a->created_at->toIso8601ZuluString(), 'outcome' => $a->status])->all())];
    }

    public function forget(string $email): void
    {
        self::replace($this->mentions->of($email), $this->mentions->former());
    }

    /** @param User|list<string> $person */
    public static function replace(User|array $person, string $former): void
    {
        self::naming($person)->each(fn (Approval $a) => $a->update(['subject' => mb_substr(Mentions::replace($a->subject, $person, $former), 0, 255), 'detail' => $a->detail === null ? null : Mentions::replace($a->detail, $person, $former)]));
    }

    /**
     * @param  User|list<string>  $person
     * @return LazyCollection<int, Approval>
     */
    private static function naming(User|array $person): LazyCollection
    {
        return Approval::query()->lazyById(200)->filter(fn (Approval $a): bool => Mentions::in("{$a->subject}\n{$a->detail}", $person));
    }
}
