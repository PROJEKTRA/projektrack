<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Support\Lists;

/** Ideas a person wrote and voted for (S-1941). The name goes with the account; idea and vote stay. */
final class PersonalIdeas implements PersonalRecords
{
    public function area(): string
    {
        return 'product';
    }

    public function export(User $person): array
    {
        $titles = Idea::query()->whereIn('id', Lists::strings(IdeaVote::query()->where('user_id', $person->id)->pluck('idea_id')))->orderBy('id')->pluck('title');

        return [
            'ideas' => array_values(Idea::query()->where('author_id', $person->id)->orderBy('id')->get()->map(fn (Idea $i): array => ['title' => $i->title, 'text' => $i->description, 'state' => $i->state, 'at' => $i->created_at->toIso8601ZuluString()])->all()),
            'votes' => array_map(fn (string $title): array => ['idea' => $title], Lists::strings($titles)),
        ];
    }

    public function open(User $person): array
    {
        return [];
    }

    /** Ideas and votes stay. The words of a customer go: what stays is the title that was written for outside, or none (S-2071). */
    public function forget(User $person, string $former): void
    {
        foreach (Idea::query()->where('author_id', $person->id)->whereNotNull('company_id')->get() as $idea) {
            $idea->update(['title' => $idea->outside_title ?? __('product:idea.erased'), 'description' => null]);
        }
    }
}
