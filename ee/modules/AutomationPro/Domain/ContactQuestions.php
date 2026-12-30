<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Privacy\ContactMentions;
use App\Privacy\ContactRecords;
use App\Privacy\NamesContacts;
use App\Privacy\OneAddress;
use App\Privacy\WarnsOfRemoval;
use Illuminate\Support\Collection;
use Modules\Crm\Contracts\ContactDirectory;

/** What a contact of a customer was asked and said (S-2000). What was decided stays, without the person. */
final readonly class ContactQuestions implements ContactRecords, NamesContacts, WarnsOfRemoval
{
    public function __construct(private Approvals $approvals, private Questions $questions, private ContactMentions $mentions, private ContactDirectory $contacts) {}

    public function area(): string
    {
        return 'customer_approvals';
    }

    public function label(): string
    {
        return __('automation_pro:approvals.title');
    }

    public function export(string $email): array
    {
        return ['questions' => array_values(OneAddress::rows(Question::query(), 'recipient', $email)->map(fn (Question $q): array => [
            'at' => $q->created_at?->toIso8601ZuluString(), 'text' => $q->shown['text'], 'approved' => $q->approved, 'answered' => $q->decided_at?->toIso8601ZuluString(), 'name' => $q->name, 'comment' => $q->comment, 'ip_address' => $q->ip_prefix, 'browser' => $q->browser,
        ])->all())];
    }

    public function names(string $email): array
    {
        return array_values(OneAddress::rows(Question::query(), 'recipient', $email)->map(fn (Question $q): string => $q->contact_name)->all());
    }

    /** What the person was asked under an address they had before is found by that address only. */
    public function warnings(string $email): array
    {
        $before = Question::query()->where('recipient', '!=', '')->distinct()->get(['contact_id', 'recipient'])
            ->filter(fn (Question $q): bool => $q->recipient !== $email && mb_strtolower($this->contacts->find($q->contact_id)['email'] ?? '') === $email)->map(fn (Question $q): string => $q->recipient)->unique()->all();

        return $before === [] ? [] : [__('automation_pro:approvals.other_address', ['addresses' => implode(', ', $before)])];
    }

    public function forget(string $email): void
    {
        $this->erase(OneAddress::rows(Question::query(), 'recipient', $email));
    }

    /** A prospect that is erased as a whole takes its contacts along. */
    public function forgetCompany(string $companyId): void
    {
        $this->erase(Question::query()->where('company_id', $companyId)->orderBy('id')->get()->toBase());
    }

    /** @param Collection<int, Question> $questions */
    private function erase(Collection $questions): void
    {
        $this->approvals->withdraw(array_values($questions->whereNull('approved')->all()));
        $this->questions->erase($questions, $this->mentions->former());
    }
}
