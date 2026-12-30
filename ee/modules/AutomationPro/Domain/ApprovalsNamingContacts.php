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
        $say = fn (string $text): string => Mentions::replace($text, $person, $former);
        self::naming($person)->each(fn (Approval $a) => $a->update([
            'subject' => mb_substr($say($a->subject), 0, 255), 'detail' => $a->detail === null ? null : $say($a->detail),
            'plan' => $a->plan === null ? null : array_map(fn (array $s): array => [...$s, 'name' => $say($s['name']), 'text' => $say($s['text'])], $a->plan),
        ]));
        // What a customer was asked. An answer keeps the hash of what was shown then; a question that waits gets a new one.
        foreach (Question::query()->lazyById(200)->filter(fn (Question $q): bool => Mentions::in("{$q->shown['text']}\n{$q->comment}", $person)) as $question) {
            $shown = [...$question->shown, 'text' => $say($question->shown['text'])];
            $question->updateQuietly(['shown' => $shown, 'comment' => $question->comment === null ? null : $say($question->comment), ...($question->approved === null ? ['shown_hash' => Question::hash($shown)] : [])]);
        }
    }

    /**
     * @param  User|list<string>  $person
     * @return LazyCollection<int, Approval>
     */
    private static function naming(User|array $person): LazyCollection
    {
        return Approval::query()->lazyById(200)->filter(fn (Approval $a): bool => Mentions::in(implode("\n", [$a->subject, $a->detail, ...array_map(fn (array $s): string => "{$s['name']}\n{$s['text']}", $a->plan ?? [])]), $person));
    }
}
