<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Samples\SampleSource;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Workflow\Contracts\Workflow;

/** Fifteen invented tasks in every state (S-1798), written directly: nobody is told and no rule starts. */
final class SampleTasks implements SampleSource
{
    /** Ending of work:samples, state, priority and days from today to the due date; by project. */
    private const array TASKS = [
        [
            ['goals', 'done', 'high', -10], ['pages', 'done', 'normal', -6], ['texts', 'in_progress', 'normal', 2], ['photos', 'in_progress', 'low', 5],
            ['draft', 'todo', 'high', 9], ['feedback', 'todo', 'normal', 14], ['build', 'todo', 'normal', 24], ['launch', 'todo', 'highest', 35],
        ],
        [
            ['offers', 'done', 'normal', -3], ['date', 'in_progress', 'high', 1], ['boxes', 'todo', 'low', 8], ['internet', 'todo', 'highest', 10],
            ['labels', 'todo', 'low', 15], ['moving', 'todo', 'high', 22], ['address', 'todo', 'normal', 30],
        ],
    ];

    public function __construct(private readonly Issues $issues, private readonly IssueTypes $types, private readonly TenantContext $tenant) {}

    public function module(): string
    {
        return 'work';
    }

    public function place(): int
    {
        return 30;
    }

    public function right(): string
    {
        return 'projects.create';
    }

    public function tables(): array
    {
        return ['issues'];
    }

    public function parts(): array
    {
        return ['work_projects', 'boards', 'issue_type_projects', 'issue_events', 'issue_watchers', 'issue_labels', 'issue_checks', 'issue_links', 'custom_field_values'];
    }

    public function make(array $ids, User $actor, string $locale): array
    {
        $today = CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC');
        $made = [];
        foreach (self::TASKS as $n => $tasks) {
            $projectId = $ids['projects'][$n] ?? null;
            $type = $projectId === null ? null : array_find($this->types->offered($projectId), fn (IssueType $t): bool => $t->standard === 'task');
            if ($projectId === null || $type === null) {
                continue;
            }
            $project = $this->issues->project($projectId);
            $workflow = $this->types->workflowOf($type, $projectId);
            $packages = array_slice($ids['work_packages'] ?? [], 3 * $n, 3);
            $rank = Rank::FIRST;
            foreach ($tasks as $i => [$key, $state, $priority, $days]) {
                $status = self::status($workflow, $state);
                $issue = Issue::query()->create([
                    'project_id' => $projectId, 'no' => $i + 1, 'issue_type_id' => $type->id, 'title' => __("work:samples.{$key}", [], $locale), 'workflow_id' => $workflow->id,
                    'status' => $status['key'], 'status_category' => $status['category'], 'priority' => $priority, 'reporter_id' => $actor->id, 'assignee_id' => $state === 'todo' ? null : $actor->id,
                    'work_package_id' => $packages[intdiv($i * count($packages), count($tasks))] ?? null, 'due_date' => $today->addDays($days)->toDateString(), 'rank' => $rank,
                    'resolved_at' => $status['category'] === 'done' ? now() : null, 'lock_version' => 1,
                ]);
                $this->issues->note($issue, 'created', null, null, $actor);
                $made[$issue->id] = self::words($issue->title, null);
                $rank = Rank::after($rank);
            }
            $project->update(['next_no' => count($tasks) + 1]);
        }

        return ['issues' => $made];
    }

    public function names(array $ids): array
    {
        $names = [];
        // A task in the bin goes with its project.
        foreach (Issue::query()->whereIn('id', $ids['issues'] ?? [])->orderBy('id')->get(['id', 'title', 'description']) as $issue) {
            $names[$issue->id] = self::words($issue->title, $issue->description);
        }

        return $names;
    }

    private static function words(string $title, ?string $description): string
    {
        return mb_substr(trim($title).(trim((string) $description) === '' ? '' : ': '.trim((string) $description)), 0, 191);
    }

    public function remove(array $ids, User $actor): void
    {
        // Also what somebody put into the bin of these projects.
        $issues = Issue::query()->withTrashed()->whereIn('project_id', $ids['projects'] ?? []);
        $children = (clone $issues)->whereNotNull('parent_id');
        $children->update(['parent_id' => null]);
        $issues->toBase()->delete();
        WorkProject::query()->whereIn('project_id', $ids['projects'] ?? [])->delete();
    }

    /** @return array{key: string, name: string, category: string, x?: int, y?: int} the first status of this kind, or where a task starts */
    private static function status(Workflow $workflow, string $category): array
    {
        return array_find($workflow->statuses, fn (array $s): bool => $s['category'] === $category) ?? $workflow->initial();
    }
}
