<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use Illuminate\Database\Eloquent\Builder;
use Modules\Work\Contracts\WayApprovals;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\WorkflowItems;

/**
 * Tasks as the items of workflows (PRD-WF-02).
 */
final class IssuesOnWorkflows implements WorkflowItems
{
    public function countByStatus(string $workflowId): array
    {
        $counts = [];
        foreach (Issue::query()->where('workflow_id', $workflowId)->toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status') as $status => $n) {
            $counts[(string) $status] = is_numeric($n) ? (int) $n : 0;
        }

        return $counts;
    }

    public function uses(string $workflowId): bool
    {
        return IssueType::query()->where('workflow_id', $workflowId)->exists()
            || IssueTypeProject::query()->where('workflow_id', $workflowId)->exists()
            || Issue::query()->withTrashed()->where('workflow_id', $workflowId)->exists();
    }

    public function needs(): array
    {
        $needs = app(WayApprovals::class)->offered() ? [Workflow::APPROVAL => (string) __('workflow:require.approval')] : [];
        foreach (app(Fields::class)->all() as $field) {
            $needs["field:{$field->id}"] = $field->name;
        }

        return $needs;
    }

    public function follow(string $workflowId, array $map, string $actorId): void
    {
        foreach ($map as $from => $to) {
            self::place(Issue::query()->withTrashed()->where('workflow_id', $workflowId)->where('status', $from)
                ->where(fn (Builder $q) => $q->where('status', '!=', $to['status'])->orWhere('status_category', '!=', $to['category'])), $workflowId, $to['status'], $to['category'], $actorId);
        }
    }

    /**
     * Put tasks onto another workflow: the status of the same name in it, else
     * the first one that stands for the same: to do, in progress or done.
     *
     * @param  Builder<Issue>  $issues
     */
    public static function onto(Builder $issues, Workflow $workflow, string $actorId): void
    {
        foreach ((clone $issues)->toBase()->distinct()->get(['status', 'status_category']) as $row) {
            $from = is_string($row->status ?? null) ? $row->status : '';
            $to = self::landing($workflow, $row);
            self::place((clone $issues)->where('status', $from), $workflow->id, $to['key'], $to['category'], $actorId);
        }
    }

    /**
     * Where a task comes to stand in another workflow.
     *
     * @param  object  $row  its status and status_category
     * @return array{key: string, name: string, category: string}
     */
    public static function landing(Workflow $workflow, object $row): array
    {
        return $workflow->status(is_string($row->status ?? null) ? $row->status : '') ?? self::like($workflow, is_string($row->status_category ?? null) ? $row->status_category : 'todo');
    }

    /** @return array{key: string, name: string, category: string} */
    public static function like(Workflow $workflow, string $category): array
    {
        return array_find($workflow->statuses, fn (array $s): bool => $s['category'] === $category) ?? $workflow->initial();
    }

    /** @param Builder<Issue> $issues */
    private static function place(Builder $issues, string $workflowId, string $status, string $category, string $actorId): void
    {
        $now = now();
        $issues->chunkById(500, function ($chunk) use ($workflowId, $status, $category, $actorId, $now): void {
            foreach ($chunk as $issue) {
                foreach (['status' => $status, 'status_category' => $category] as $field => $value) {
                    if ($issue->getAttribute($field) !== $value) {
                        IssueEvent::query()->create(['issue_id' => $issue->id, 'actor_id' => $actorId, 'field' => $field, 'old_value' => $issue->getAttribute($field), 'new_value' => $value, 'taken' => false, 'occurred_at' => $now]);
                    }
                }
                $issue->update(['workflow_id' => $workflowId, 'status' => $status, 'status_category' => $category, 'resolved_at' => $category === 'done' ? ($issue->resolved_at ?? $now) : null, 'lock_version' => $issue->lock_version + 1]);
            }
        });
    }
}
