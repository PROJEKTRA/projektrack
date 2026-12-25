<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Support\Lists;

/** Tasks, comments and time on tasks of a person (S-1765, S-1766). The work stays; own filters go. */
final readonly class PersonalTasks implements PersonalRecords
{
    public function __construct(private IssueReader $reader) {}

    public function area(): string
    {
        return 'work';
    }

    public function export(User $person): array
    {
        $comments = IssueComment::query()->withTrashed()->where('author_id', $person->id)->orderBy('id')->get();
        $times = IssueTime::query()->where('user_id', $person->id)->orderBy('work_date')->orderBy('id')->get();
        $own = Issue::query()->withTrashed()->where(fn ($q) => $q->where('reporter_id', $person->id)->orWhere('assignee_id', $person->id))->orderBy('id')->get();
        $keys = [];
        foreach ($own->concat(Issue::query()->withTrashed()->whereIn('id', array_values(array_unique([...Lists::strings($comments->pluck('issue_id')), ...Lists::strings($times->pluck('issue_id'))])))->get()) as $issue) {
            $keys[$issue->id] = $this->reader->key($issue);
        }

        return [
            'tasks' => array_values($own->map(fn (Issue $i): array => [
                'task' => $keys[$i->id] ?? null, 'title' => $i->title, 'reported' => $i->reporter_id === $person->id, 'assigned' => $i->assignee_id === $person->id, 'created' => $i->created_at->toIso8601ZuluString(),
                // The text of somebody else's task is not about the person.
                'text' => $i->reporter_id === $person->id ? $i->description : null,
            ])->all()),
            'comments' => array_values($comments->map(fn (IssueComment $c): array => ['task' => $keys[$c->issue_id] ?? null, 'written' => $c->created_at->toIso8601ZuluString(), 'text' => $c->body])->all()),
            'time' => array_values($times->map(fn (IssueTime $t): array => ['task' => $keys[$t->issue_id] ?? null, 'day' => $t->work_date->toDateString(), 'minutes' => $t->minutes, 'text' => $t->note])->all()),
            'filters' => array_values(WorkFilter::query()->where('owner_id', $person->id)->orderBy('id')->get()->map(fn (WorkFilter $f): array => ['name' => $f->name, 'question' => $f->query, 'shared' => $f->shared])->all()),
        ];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void
    {
        IssueWatcher::query()->where('user_id', $person->id)->delete();
        WorkFilterTile::query()->where('user_id', $person->id)->delete();
        WorkFilter::query()->where('owner_id', $person->id)->where('shared', false)->get()->each(fn (WorkFilter $f) => $f->delete());
    }
}
