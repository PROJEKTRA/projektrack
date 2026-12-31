<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use Modules\Crm\Contracts\ContactDirectory;

/** Ideas a contact of a customer asked for (S-1941). Who asked is forgotten; that the customer asked stays. */
final class ContactIdeas implements ContactRecords
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    public function area(): string
    {
        return 'product';
    }

    public function label(): string
    {
        return __('product:idea.title');
    }

    public function export(string $email): array
    {
        $rows = [];
        foreach ($this->of(IdeaRequest::class, $email) as $request) {
            $idea = Idea::query()->find($request->idea_id);
            if ($idea !== null) {
                $rows[] = ['title' => $idea->titleFor($request->company_id, false), 'state' => $idea->state];
            }
        }

        $answers = OneAddress::rows(IdeaMail::query(), 'recipient', $email);
        $titles = Idea::query()->whereIn('id', $answers->pluck('idea_id'))->pluck('title', 'id');

        return ['asked_for' => $rows, 'answers' => array_values($answers->map(fn (IdeaMail $m): array => ['title' => $m->title ?? $titles->get($m->idea_id), 'state' => $m->state, 'answer' => $m->answer, 'at' => $m->created_at->toIso8601ZuluString()])->all())];
    }

    public function forget(string $email): void
    {
        foreach ([...$this->of(IdeaRequest::class, $email, true), ...$this->of(IdeaVote::class, $email, true)] as $row) {
            $row->update(['contact_id' => null]);
        }
        OneAddress::rows(IdeaMail::query(), 'recipient', $email)->each(fn (IdeaMail $m) => $m->delete());
    }

    /**
     * @param  class-string<IdeaRequest>|class-string<IdeaVote>  $of
     * @return list<IdeaRequest|IdeaVote> those of the address; with $gone also those whose contact was removed already
     */
    private function of(string $of, string $email, bool $gone = false): array
    {
        $found = [];
        foreach ($of::query()->whereNotNull('contact_id')->lazyById(200) as $request) {
            $contact = $this->contacts->find((string) $request->contact_id);
            if ($contact === null ? $gone : mb_strtolower((string) $contact['email']) === $email) {
                $found[] = $request;
            }
        }

        return $found;
    }
}
