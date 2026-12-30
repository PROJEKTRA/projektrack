<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Audit\AuditLog;
use App\I18n\Strings;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\Workflows;

/**
 * Types of tasks (PRD-TASK-01) and the workflow each one runs on, in the
 * company or in one project.
 */
final class IssueTypes
{
    /** Shipped types with their level. */
    private const array STANDARD = ['epic' => 1, 'story' => 0, 'task' => 0, 'bug' => 0, 'subtask' => -1];

    public const array LEVELS = [1, 0, -1];

    /** @var list<IssueType>|null read once per request */
    private ?array $types = null;

    /** @var array<string, array<string, IssueTypeProject>> */
    private array $own = [];

    public function __construct(private readonly Workflows $workflows, private readonly Strings $strings, private readonly AuditLog $audit) {}

    /** @return list<IssueType> in their order, also those no longer offered */
    public function all(): array
    {
        if ($this->types === null) {
            if (IssueType::query()->doesntExist()) {
                $this->ship();
            }
            $this->types = array_values(IssueType::query()->orderBy('sort_order')->orderBy('id')->get()->all());
        }

        return $this->types;
    }

    /**
     * Only the tasks of these levels. Nearly all tasks are of them: the condition is written so that the database
     * does not go by the index on the type and fetch each task alone, which takes ten times as long (S-1768).
     *
     * @param  Builder<Issue>  $issues
     * @return Builder<Issue>
     */
    public function ofLevels(Builder $issues, int ...$levels): Builder
    {
        return $issues->whereIn(DB::raw("coalesce(issue_type_id, '')"), array_column(array_filter($this->all(), fn (IssueType $t): bool => in_array($t->level, $levels, true)), 'id'));
    }

    /** @return list<IssueType> types a new task of the project can have */
    public function offered(string $projectId): array
    {
        $own = $this->ownOf($projectId);

        return array_values(array_filter($this->all(), fn (IssueType $t): bool => $t->active && ($own[$t->id]->enabled ?? true)));
    }

    public function find(string $id): ?IssueType
    {
        return array_find($this->all(), fn (IssueType $t): bool => $t->id === $id);
    }

    public function name(IssueType $type): string
    {
        return str_starts_with($type->name, 'work:type.') ? $this->strings->get($type->name) : $type->name;
    }

    /** The workflow the tasks of a type run on in a project. */
    public function workflowOf(IssueType $type, string $projectId): Workflow
    {
        return $this->workflows->find($this->ownOf($projectId)[$type->id]->workflow_id ?? $type->workflow_id) ?? throw new \LogicException('A type has a workflow.');
    }

    /** @return array<string, IssueTypeProject> by type */
    public function ownOf(string $projectId): array
    {
        if (! isset($this->own[$projectId])) {
            $this->own[$projectId] = [];
            foreach (IssueTypeProject::query()->where('project_id', $projectId)->get() as $own) {
                $this->own[$projectId][$own->issue_type_id] = $own;
            }
        }

        return $this->own[$projectId];
    }

    /** @param array{name: string, level: int, workflow_id: string, active: bool} $data */
    public function save(?string $id, array $data, User $actor): IssueType
    {
        $this->knownWorkflow($data['workflow_id']);
        $type = DB::transaction(function () use ($id, $data, $actor): IssueType {
            $type = $id === null ? null : IssueType::query()->lockForUpdate()->findOrFail($id);
            $before = $type?->workflow_id;
            if ($type === null) {
                $type = IssueType::query()->create([...$data, 'sort_order' => (IssueType::query()->orderByDesc('sort_order')->first()->sort_order ?? 0) + 1]);
            } else {
                // Its tasks stand where this level may stand.
                if ($type->level !== $data['level'] && Issue::query()->withTrashed()->where('issue_type_id', $type->id)->exists()) {
                    throw ValidationException::withMessages(['level' => __('work:errors.level_used')]);
                }
                // A shipped name keeps following the language while nobody writes over it.
                $type->update([...$data, 'name' => $data['name'] === $this->name($type) ? $type->name : $data['name']]);
            }
            $this->forget();
            $this->settle($type->id, null, $actor);
            $this->audit->record('work.type_saved', $type, ['name' => $data['name'], 'active' => $data['active'], 'workflow' => $data['workflow_id'], 'workflow_before' => $before], $actor);

            return $type;
        }, 3);
        $this->forget();

        return $type;
    }

    /** Use a type otherwise in one project; without differences it follows the company again. */
    public function saveFor(string $projectId, string $typeId, bool $enabled, ?string $workflowId, User $actor): void
    {
        if ($workflowId !== null) {
            $this->knownWorkflow($workflowId);
        }
        DB::transaction(function () use ($projectId, $typeId, $enabled, $workflowId, $actor): void {
            $type = IssueType::query()->findOrFail($typeId);
            $workflowId = $workflowId === $type->workflow_id ? null : $workflowId;
            $now = $this->workflowOf($type, $projectId);
            // Who leads a project is not the one to take the check by a second person away from its tasks.
            $next = $workflowId === null ? $type->workflow_id : $workflowId;
            if ($now->id !== $next && ! $actor->can('work.issue_types.manage') && $this->passes($typeId, $projectId, $now, $this->workflows->find($next))) {
                throw ValidationException::withMessages(['workflow_id' => __('work:errors.workflow_checked')]);
            }
            if ($enabled && $workflowId === null) {
                IssueTypeProject::query()->where('project_id', $projectId)->where('issue_type_id', $typeId)->delete();
            } else {
                IssueTypeProject::query()->updateOrCreate(['project_id' => $projectId, 'issue_type_id' => $typeId], ['enabled' => $enabled, 'workflow_id' => $workflowId]);
            }
            $this->forget();
            $this->settle($typeId, $projectId, $actor);
            $this->audit->record('work.type_in_project', $type, ['project' => $projectId, 'enabled' => $enabled, 'workflow' => $workflowId], $actor);
        }, 3);
        $this->forget();
    }

    /** Move the tasks of a type onto the workflow that holds for them now. */
    private function settle(string $typeId, ?string $projectId, User $actor): void
    {
        $type = $this->find($typeId);
        if ($type === null) {
            return;
        }
        $projects = Issue::query()->withTrashed()->where('issue_type_id', $typeId)->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))->distinct()->pluck('project_id');
        foreach (Lists::strings($projects) as $project) {
            $workflow = $this->workflowOf($type, $project);
            IssuesOnWorkflows::onto(Issue::query()->withTrashed()->where('issue_type_id', $typeId)->where('project_id', $project)->where('workflow_id', '!=', $workflow->id), $workflow, $actor->id);
        }
    }

    /** Whether tasks would get around a check: out of the workflow that has it, or into it behind the step for other eyes. */
    private function passes(string $typeId, string $projectId, Workflow $from, ?Workflow $to): bool
    {
        $rows = Issue::query()->withTrashed()->where('project_id', $projectId)->where('issue_type_id', $typeId)->toBase()->distinct()->get(['status', 'status_category']);
        if ($rows->isEmpty() || $to === null) {
            return false;
        }

        return array_any($from->transitions, Workflow::closed(...))
            || $rows->contains(fn (object $row): bool => $to->checked(IssuesOnWorkflows::landing($to, $row)['key']));
    }

    private function knownWorkflow(string $id): void
    {
        if ($this->workflows->find($id) === null) {
            throw ValidationException::withMessages(['workflow_id' => __('work:errors.workflow')]);
        }
    }

    private function ship(): void
    {
        $workflow = $this->workflows->standard('simple')->id;
        $order = 0;
        try {
            DB::transaction(function () use ($workflow, &$order): void {
                foreach (self::STANDARD as $key => $level) {
                    IssueType::query()->create(['name' => "work:type.{$key}", 'standard' => $key, 'level' => $level, 'workflow_id' => $workflow, 'active' => true, 'sort_order' => ++$order]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody else was first.
        }
    }

    private function forget(): void
    {
        $this->types = null;
        $this->own = [];
    }
}
