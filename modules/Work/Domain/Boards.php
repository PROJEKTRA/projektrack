<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The board of a project (PRD-TASK-04): its columns hold statuses, written as
 * "workflow.status", because the types of a project can run on several workflows.
 *
 * @phpstan-type Column array{name: string, statuses: list<string>, limit: int|null, category: string}
 */
final class Boards
{
    public function __construct(private readonly IssueTypes $types, private readonly AuditLog $audit) {}

    public function kind(string $projectId): string
    {
        return Board::query()->where('project_id', $projectId)->first()->kind ?? 'kanban';
    }

    public function doneDays(string $projectId): int
    {
        return Board::query()->where('project_id', $projectId)->first()->done_days ?? Board::DONE_DAYS;
    }

    /**
     * Cards of several projects: the open ones, and the finished ones for as
     * long as the board of their project keeps them.
     *
     * @param  Builder<Issue>  $query
     */
    public function stillShown(Builder $query): void
    {
        $own = Board::query()->whereNotNull('done_days')->get(['project_id', 'done_days']);
        $query->where('status_category', '!=', 'done')
            ->orWhere(fn (Builder $q) => $q->whereNotIn('project_id', $own->pluck('project_id'))->where('resolved_at', '>=', now()->subDays(Board::DONE_DAYS)));
        foreach ($own->groupBy('done_days') as $days => $boards) {
            $query->orWhere(fn (Builder $q) => $q->whereIn('project_id', $boards->pluck('project_id'))->where('resolved_at', '>=', now()->subDays((int) $days)));
        }
    }

    /** @return array<string, mixed>|null */
    public function view(string $projectId): ?array
    {
        return Board::query()->where('project_id', $projectId)->first()?->view;
    }

    /** @param array<string, mixed>|null $view null to stop sharing one */
    public function share(string $projectId, ?array $view, User $actor): void
    {
        $board = Board::query()->firstOrNew(['project_id' => $projectId], ['kind' => 'kanban']);
        $board->view = $view;
        $board->save();
        $this->audit->record('work.board_saved', $board, ['project' => $projectId, 'shared_view' => $view !== null], $actor);
    }

    /**
     * The columns somebody chose, and one more for each status in none of them,
     * so no task is ever missing on the board.
     *
     * @return list<Column>
     */
    public function columns(string $projectId): array
    {
        $statuses = $this->statuses($projectId);
        $columns = [];
        foreach (Board::query()->where('project_id', $projectId)->first()->columns ?? [] as $column) {
            $known = array_values(array_intersect($column['statuses'], array_keys($statuses)));
            $columns[] = ['name' => $column['name'], 'statuses' => $known, 'limit' => $column['limit'], 'category' => $known === [] ? 'todo' : $statuses[$known[0]]['category']];
        }
        $placed = array_merge([], ...array_column($columns, 'statuses'));
        $rest = [];
        foreach ($statuses as $id => $status) {
            if (in_array($id, $placed, true)) {
                continue;
            }
            // The same name in two workflows is one column.
            $key = mb_strtolower($status['name']).'|'.$status['category'];
            $rest[$key] ??= ['name' => $status['name'], 'statuses' => [], 'limit' => null, 'category' => $status['category']];
            $rest[$key]['statuses'][] = $id;
        }
        usort($rest, fn (array $a, array $b): int => array_search($a['category'], ['todo', 'in_progress', 'done'], true) <=> array_search($b['category'], ['todo', 'in_progress', 'done'], true));

        return [...$columns, ...$rest];
    }

    /** @return array<string, array{name: string, category: string, workflow: string}> every status a card of the project can have, by "workflow.status" */
    public function statuses(string $projectId): array
    {
        $statuses = [];
        foreach ($this->types->all() as $type) {
            // What holds others stands in the backlog, not on the board.
            if ($type->level === 1) {
                continue;
            }
            $workflow = $this->types->workflowOf($type, $projectId);
            foreach ($workflow->statuses as $status) {
                $statuses["{$workflow->id}.{$status['key']}"] = ['name' => $status['name'], 'category' => $status['category'], 'workflow' => $workflow->name];
            }
        }

        return $statuses;
    }

    /** @param list<array{name: string, statuses: list<string>, limit: int|null}>|null $columns null for one per status */
    public function save(string $projectId, string $kind, ?array $columns, User $actor, ?int $doneDays = null): void
    {
        $all = array_merge([], ...array_column($columns ?? [], 'statuses'));
        if (count($all) !== count(array_unique($all)) || array_diff($all, array_keys($this->statuses($projectId))) !== []) {
            throw ValidationException::withMessages(['columns' => __('work:errors.columns')]);
        }
        // Not said: stays as it was.
        $board = Board::query()->updateOrCreate(['project_id' => $projectId], ['kind' => $kind, 'columns' => $columns === [] ? null : $columns, ...($doneDays === null ? [] : ['done_days' => $doneDays])]);
        $this->audit->record('work.board_saved', $board, ['project' => $projectId, 'kind' => $kind], $actor);
    }
}
