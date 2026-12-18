<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use App\Search\SearchHit;
use App\Search\SearchSource;
use App\Support\Contains;
use Illuminate\Database\Eloquent\Builder;

/**
 * Projects in the global search (PRD-CORE-08): those of the project list.
 * Only name and number are searched, never the own fields, which may be restricted.
 */
final class ProjectSearchSource implements SearchSource
{
    public function __construct(private readonly Projects $projects) {}

    public function key(): string
    {
        return 'projects';
    }

    public function module(): string
    {
        return 'projects';
    }

    public function scope(): string
    {
        return 'projects:read';
    }

    public function label(): string
    {
        return 'projects:title';
    }

    public function search(User $user, string $term, int $limit): array
    {
        return array_values($this->projects->visibleTo($user)->where('status', 'active')
            ->where(function (Builder $q) use ($term): void {
                Contains::where($q, 'name', $term);
                $q->orWhere(fn (Builder $n) => Contains::where($n, 'number', $term));
            })
            ->orderBy('name')->orderBy('id')->limit($limit)->get()
            ->map(fn (Project $p): SearchHit => new SearchHit($p->id, $p->name, $p->number, route('projects.show', $p->id, false)))
            ->all());
    }
}
