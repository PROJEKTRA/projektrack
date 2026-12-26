<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\TaskChoices;

/** The rights are those of the task pages: who may create, and who may give a task to whom. */
final class TaskFinder implements TaskChoices
{
    private const int MOST = 10;

    public function __construct(private readonly Access $access, private readonly IssueReader $reader, private readonly IssueTypes $types, private readonly ProjectDirectory $directory) {}

    public function projects(User $user): array
    {
        return array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name'], 'number' => $p['number']], $this->access->projects($user, 'work.create'));
    }

    public function type(string $projectId): ?string
    {
        $offered = $this->types->offered($projectId);

        return (array_find($offered, fn (IssueType $t): bool => $t->standard === 'task') ?? array_find($offered, fn (IssueType $t): bool => $t->level === 0))?->id;
    }

    /** @return list<Issue> tasks of active projects the person sees, by key or by words of the title */
    public function matching(User $user, string $text, int $most = self::MOST): array
    {
        if ($this->access->projectIds($user) === []) {
            return [];
        }
        $query = $this->access->visible(Issue::query(), $user)->whereIn('project_id', array_column($this->directory->active(), 'id'));
        // A key means that task and no other whose title mentions it.
        $found = preg_match('/^([a-z][a-z0-9]*)-(\d{1,9})\z/i', trim($text), $m) === 1
            ? $query->whereIn('project_id', WorkProject::query()->where('key', strtoupper($m[1]))->select('project_id'))->where('no', (int) $m[2])->get()
            : $this->reader->filter($query, ['q' => trim($text)], $user)->orderByDesc('updated_at')->orderByDesc('id')->limit($most)->get();

        return array_values($found->all());
    }

    public function find(User $user, string $text): array
    {
        return array_map(function (Issue $issue) use ($user): array {
            $others = $this->access->may($user, 'work.assign', $issue->project_id);
            // Whoever works on tasks may take one that nobody has.
            $take = $issue->assignee_id === null && $this->access->may($user, 'work.transition', $issue->project_id);

            return [
                'id' => $issue->id, 'key' => $this->reader->key($issue), 'title' => $issue->title,
                'people' => $others ? [...$this->access->people($issue->project_id), $user->id => $user->name] : ($take ? [$user->id => $user->name] : []),
                'others' => $others,
            ];
        }, $this->matching($user, $text));
    }
}
