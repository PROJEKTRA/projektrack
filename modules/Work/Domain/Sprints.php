<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sprints of a project (PRD-TASK-04): planned, then one active at a time, then
 * closed with what came out of it. The burndown is read from the history of
 * the tasks, so it also shows what was added or taken out on the way.
 *
 * @phpstan-import-type Sum from Sprint
 * @phpstan-import-type Day from Sprint
 */
final class Sprints
{
    private const array FIELDS = ['sprint_id', 'points', 'status_category'];

    public function __construct(private readonly Issues $issues, private readonly IssueTypes $types, private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

    /** @param array{name: string, goal: string|null, start_date: string|null, end_date: string|null} $data */
    public function save(string $projectId, ?Sprint $sprint, array $data, User $actor): Sprint
    {
        if ($sprint?->state === 'closed') {
            throw ValidationException::withMessages(['sprint' => __('work:errors.sprint_closed')]);
        }
        if ($data['start_date'] !== null && $data['end_date'] !== null && $data['end_date'] < $data['start_date']) {
            throw ValidationException::withMessages(['end_date' => __('work:errors.due_before_start')]);
        }
        if ($sprint?->state === 'active' && ($data['start_date'] === null || $data['end_date'] === null)) {
            throw ValidationException::withMessages(['end_date' => __('work:errors.sprint_dates')]);
        }
        if ($sprint === null) {
            $sprint = Sprint::query()->create([...$data, 'project_id' => $projectId, 'state' => 'planned']);
        } else {
            $sprint->update($data);
        }
        $this->audit->record('work.sprint_saved', $sprint, ['name' => $data['name']], $actor);

        return $sprint;
    }

    public function start(string $id, User $actor): void
    {
        $this->alone($id, function (Sprint $sprint) use ($actor): void {
            if ($sprint->state !== 'planned') {
                throw ValidationException::withMessages(['sprint' => __('work:errors.sprint_state')]);
            }
            if (Sprint::query()->where('project_id', $sprint->project_id)->where('state', 'active')->exists()) {
                throw ValidationException::withMessages(['sprint' => __('work:errors.sprint_active')]);
            }
            if ($sprint->end_date === null || $sprint->end_date->toDateString() < $this->today()) {
                throw ValidationException::withMessages(['sprint' => __('work:errors.sprint_dates')]);
            }
            $sum = ['points' => 0.0, 'count' => 0];
            foreach ($this->counted(Issue::query()->where('sprint_id', $sprint->id)->where('status_category', '!=', 'done')->get()->all()) as $issue) {
                $sum = ['points' => $sum['points'] + (float) $issue->points, 'count' => $sum['count'] + 1];
            }
            // It starts today, whatever was planned.
            $sprint->update(['state' => 'active', 'start_date' => $this->today(), 'started_at' => now(), 'plan' => $sum]);
            $this->audit->record('work.sprint_started', $sprint, ['name' => $sprint->name], $actor);
        });
    }

    /** Ends the sprint; what is not done goes to another planned one, or back to the backlog. */
    public function close(string $id, ?string $nextId, User $actor): void
    {
        $this->alone($id, function (Sprint $sprint) use ($nextId, $actor): void {
            if ($sprint->state !== 'active') {
                throw ValidationException::withMessages(['sprint' => __('work:errors.sprint_state')]);
            }
            if ($nextId !== null && Sprint::query()->where('project_id', $sprint->project_id)->where('state', 'planned')->whereKey($nextId)->doesntExist()) {
                throw ValidationException::withMessages(['next' => __('work:errors.sprint')]);
            }
            $now = CarbonImmutable::now();
            $issues = Issue::query()->where('sprint_id', $sprint->id)->get();
            $sums = ['done' => ['points' => 0.0, 'count' => 0], 'left' => ['points' => 0.0, 'count' => 0]];
            foreach ($this->counted($issues->all()) as $issue) {
                $key = $issue->status_category === 'done' ? 'done' : 'left';
                $sums[$key] = ['points' => $sums[$key]['points'] + (float) $issue->points, 'count' => $sums[$key]['count'] + 1];
            }
            $result = [...$sums, 'days' => $this->days($sprint, $now)];
            $sprint->update(['state' => 'closed', 'completed_at' => $now, 'result' => $result]);
            foreach ($issues as $issue) {
                if ($issue->status_category !== 'done') {
                    $this->issues->note($issue, 'sprint_id', $sprint->id, $nextId, $actor);
                    $issue->update(['sprint_id' => $nextId, 'lock_version' => $issue->lock_version + 1]);
                }
            }
            $this->audit->record('work.sprint_closed', $sprint, ['name' => $sprint->name, 'done' => $sums['done']['count'], 'left' => $sums['left']['count']], $actor);
        });
    }

    /**
     * Sprints that are not closed and touch a period, for other modules.
     *
     * @param  list<string>  $projectIds
     * @return list<array{kind: string, name: string, project_id: string, from: string, to: string}>
     */
    public function between(array $projectIds, string $from, string $to): array
    {
        $found = [];
        foreach (Sprint::query()->whereIn('project_id', $projectIds)->where('state', '!=', 'closed')->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->orderBy('start_date')->limit(50)->get() as $s) {
            $found[] = ['kind' => 'sprint', 'name' => $s->name, 'project_id' => $s->project_id, 'from' => (string) $s->start_date?->toDateString(), 'to' => (string) $s->end_date?->toDateString()];
        }

        return $found;
    }

    /** Only a planned one; its tasks go back to the backlog. */
    public function delete(string $id, User $actor): void
    {
        $this->alone($id, function (Sprint $sprint) use ($actor): void {
            if ($sprint->state !== 'planned') {
                throw ValidationException::withMessages(['sprint' => __('work:errors.sprint_state')]);
            }
            foreach (Issue::query()->withTrashed()->where('sprint_id', $sprint->id)->get() as $issue) {
                $this->issues->note($issue, 'sprint_id', $sprint->id, null, $actor);
                $issue->update(['sprint_id' => null, 'lock_version' => $issue->lock_version + 1]);
            }
            $this->audit->record('work.sprint_deleted', $sprint, ['name' => $sprint->name], $actor);
            $sprint->delete();
        });
    }

    /**
     * What was still open at the end of each day of a sprint, up to now.
     *
     * @return list<Day>
     */
    public function burndown(Sprint $sprint): array
    {
        return $sprint->result['days'] ?? ($sprint->state === 'active' ? $this->days($sprint, CarbonImmutable::now()) : []);
    }

    /** @return list<array{name: string, planned: Sum, done: Sum}> the last eight closed sprints, oldest first */
    public function velocity(string $projectId): array
    {
        $none = ['points' => 0.0, 'count' => 0];

        return array_values(Sprint::query()->where('project_id', $projectId)->where('state', 'closed')->orderByDesc('completed_at')->limit(8)->get()->reverse()
            ->map(fn (Sprint $s): array => ['name' => $s->name, 'planned' => $s->plan ?? $none, 'done' => $s->result['done'] ?? $none])->all());
    }

    /** @return list<Day> */
    private function days(Sprint $sprint, CarbonImmutable $until): array
    {
        if ($sprint->started_at === null || $sprint->start_date === null) {
            return [];
        }
        // Who left before the start was in no day of it.
        $moved = IssueEvent::query()->where('field', 'sprint_id')->where('occurred_at', '>=', $sprint->started_at)->where(fn ($q) => $q->where('old_value', $sprint->id)->orWhere('new_value', $sprint->id))->distinct()->pluck('issue_id');
        $state = [];
        foreach ($this->counted(Issue::query()->where('project_id', $sprint->project_id)->where(fn ($q) => $q->where('sprint_id', $sprint->id)->orWhereIn('id', $moved))->get(['id', 'issue_type_id', 'sprint_id', 'points', 'status_category'])->all()) as $issue) {
            $state[$issue->id] = ['sprint_id' => $issue->sprint_id, 'points' => $issue->points, 'status_category' => $issue->status_category];
        }
        $events = IssueEvent::query()->whereIn('issue_id', array_keys($state))->whereIn('field', self::FIELDS)->where('occurred_at', '>=', $sprint->started_at)->orderByDesc('occurred_at')->orderByDesc('id')->get(['issue_id', 'field', 'old_value', 'occurred_at'])->all();
        $zone = $this->tenant->current()->timezone;
        $first = $sprint->start_date->toDateString();
        $days = [];
        $next = 0;
        // Backwards from now: undo what happened after the end of each day.
        for ($day = $until->setTimezone($zone); $day->toDateString() >= $first; $day = $day->subDay()) {
            $end = $day->endOfDay()->min($until);
            for (; isset($events[$next]) && $events[$next]->occurred_at->gt($end); $next++) {
                $state[$events[$next]->issue_id][$events[$next]->field] = $events[$next]->old_value;
            }
            $open = array_filter($state, fn (array $s): bool => $s['sprint_id'] === $sprint->id && $s['status_category'] !== 'done');
            $days[] = ['day' => $day->toDateString(), 'points' => array_sum(array_map(floatval(...), array_column($open, 'points'))), 'count' => count($open)];
        }

        return array_reverse($days);
    }

    /**
     * Without epics and sub-tasks, which would count the same work twice.
     *
     * @param  array<int, Issue>  $issues
     * @return list<Issue>
     */
    private function counted(array $issues): array
    {
        return array_values(array_filter($issues, fn (Issue $i): bool => $this->types->find($i->issue_type_id)?->level === 0));
    }

    /** @param callable(Sprint): void $do */
    private function alone(string $id, callable $do): void
    {
        $projectKey = $this->issues->project(Sprint::query()->findOrFail($id)->project_id)->id;
        DB::transaction(function () use ($id, $projectKey, $do): void {
            // One change of sprints at a time in a project.
            WorkProject::query()->lockForUpdate()->findOrFail($projectKey);
            $do(Sprint::query()->lockForUpdate()->findOrFail($id));
        }, 3);
    }

    private function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }
}
