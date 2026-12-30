<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Models\SharedLink;
use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use App\Privacy\ProvenLinks;
use App\Support\Lists;

/** What a contact of a customer was asked and said (S-2000). An answer is proof and stays; a question without one goes. */
final readonly class ContactQuestions implements ContactRecords, ProvenLinks
{
    public function __construct(private Approvals $approvals) {}

    public function area(): string
    {
        return 'approvals';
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

    public function forget(string $email): void
    {
        $open = OneAddress::rows(Question::query()->whereNull('approved'), 'recipient', $email);
        $this->approvals->withdraw(array_values($open->all()));
        Question::query()->whereKey($open->modelKeys())->delete();
    }

    public function proven(array $linkIds): array
    {
        return Lists::strings(SharedLink::query()->whereIn('id', $linkIds)->where('target_type', CustomerLink::TYPE)->whereIn('target_id', Question::query()->select('id')->whereNotNull('approved'))->pluck('id'));
    }
}
