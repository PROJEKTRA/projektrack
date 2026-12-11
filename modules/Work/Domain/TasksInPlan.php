<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use Modules\Projects\Contracts\PlanSource;

/**
 * Tasks in the plan of their project (PRD-GANTT-01): below the task they are
 * a part of, or below their work package.
 */
final class TasksInPlan implements PlanSource
{
    public const int MOST = 2000;

    public function __construct(private readonly Access $access, private readonly IssueReader $reader, private readonly Issues $issues) {}

    public function pieces(string $projectId, User $user): array
    {
        if (! $this->access->may($user, 'work.view', $projectId)) {
            return [];
        }
        $edit = $this->access->may($user, 'work.edit', $projectId);
        // Finished work without days says nothing in a plan.
        $issues = Issue::query()->where('project_id', $projectId)
            ->where(fn ($q) => $q->where('status_category', '!=', 'done')->orWhereNotNull('due_date')->orWhereNotNull('start_date'))
            ->orderBy('rank')->orderBy('id')->limit(self::MOST)->get();
        $packages = $issues->pluck('work_package_id', 'id');
        $pieces = [];
        foreach ($this->reader->rows($issues) as $r) {
            $package = $packages[$r['id']] ?? null;
            $pieces[] = [
                'key' => "issue:{$r['id']}", 'type' => 'issue', 'id' => $r['id'],
                'parent' => $r['parent_id'] !== null ? "issue:{$r['parent_id']}" : (is_string($package) ? "package:{$package}" : null),
                'code' => $r['key'], 'name' => $r['title'], 'start' => $r['start_date'], 'end' => $r['due_date'], 'done' => $r['category'] === 'done',
                'people' => $r['assignee'] === null ? [] : [$r['assignee']['name']], 'href' => route('work.show', $r['id'], false), 'editable' => $edit,
            ];
        }

        return $pieces;
    }

    public function plan(string $id, ?string $start, ?string $end, User $user): void
    {
        $this->access->issue($id, $user, 'work.edit');
        $this->issues->change($id, ['start_date' => $start, 'due_date' => $end], null, null, $user);
    }
}
