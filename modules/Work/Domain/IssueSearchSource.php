<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;

/** Tasks in the global search (PRD-CORE-08): those of the task list, in the projects the person may see. */
final class IssueSearchSource implements SearchSource
{
    public function __construct(private readonly Access $access, private readonly IssueReader $reader) {}

    public function key(): string
    {
        return 'tasks';
    }

    public function module(): string
    {
        return 'work';
    }

    public function scope(): string
    {
        return 'work:read';
    }

    public function label(): string
    {
        return 'work:title';
    }

    public function search(User $user, string $term, int $limit): array
    {
        if ($this->access->projectIds($user) === []) {
            return [];
        }

        return array_values($this->reader->filter($this->access->visible(Issue::query(), $user), ['q' => $term], $user)
            ->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Issue $i): SearchHit => new SearchHit($i->id, $i->title, $this->reader->key($i), route('work.show', $i->id, false)))
            ->all());
    }
}
