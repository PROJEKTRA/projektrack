<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;

/** Ideas a person wrote and voted for (S-1941). The name goes with the account; idea and vote stay. */
final class PersonalIdeas implements PersonalRecords
{
    public function area(): string
    {
        return 'product';
    }

    public function export(User $person): array
    {
        $votes = IdeaVote::query()->where('user_id', $person->id)->orderBy('idea_id')->get();
        $ideas = Idea::query()->whereIn('id', $votes->pluck('idea_id'))->get()->keyBy('id');
        // A contact of a customer is not handed the words of another one.
        $title = fn (IdeaVote $v, ?Idea $i): ?string => $v->company_id === null ? $i?->title : $i?->titleFor($v->company_id, true);

        return [
            'ideas' => array_values(Idea::query()->where('author_id', $person->id)->orderBy('id')->get()->map(fn (Idea $i): array => ['title' => $i->title, 'text' => $i->description, 'state' => $i->state, 'at' => $i->created_at->toIso8601ZuluString()])->all()),
            'votes' => array_values($votes->map(fn (IdeaVote $v): array => ['idea' => $title($v, $ideas->get($v->idea_id))])->all()),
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
            $title = $idea->outside_title ?? __('product:idea.erased');
            IdeaMail::query()->where('idea_id', $idea->id)->update(['title' => $title]);
            $idea->update(['title' => $title, 'description' => null]);
        }
    }
}
