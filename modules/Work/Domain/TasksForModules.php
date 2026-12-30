<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\AppNotification;
use App\Models\User;
use App\Support\Contains;
use Illuminate\Database\Eloquent\Builder as Eloquent;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\TaskChoices;
use Modules\Work\Contracts\Tasks;
use Modules\Workflow\Contracts\Workflows;

/** Tasks for a module with a record of its own beside them. */
final readonly class TasksForModules implements Tasks
{
    public function __construct(private Issues $issues, private IssueReader $reader, private IssueTypes $types, private Fields $fields, private Access $access, private Workflows $workflows, private TaskChoices $choices, private IssueTimes $times) {}

    public function create(string $projectId, array $task, User $author): string
    {
        $type = $task['issue_type_id'] !== null && in_array($task['issue_type_id'], array_column($this->types->offered($projectId), 'id'), true) ? $task['issue_type_id'] : $this->choices->type($projectId);
        $id = $this->issues->create($projectId, [
            'title' => $task['title'], ...($type === null ? [] : ['issue_type_id' => $type]), 'priority' => $task['priority'], 'work_package_id' => $task['work_package_id'],
        ], [], $author)->id;
        foreach ($task['fields'] as $field => $value) {
            try {
                $this->issues->change($id, [], null, null, $author, [$field => $value]);
            } catch (ValidationException) {
                // The task is worth more than one of its fields.
            }
        }

        return $id;
    }

    public function facts(array $ids): array
    {
        $issues = Issue::query()->whereIn('id', $ids)->get();
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', $issues->pluck('assignee_id')->filter()->unique()->values())->pluck('name', 'id')->all();
        $facts = [];
        foreach ($issues as $issue) {
            $facts[$issue->id] = [
                'id' => $issue->id, 'key' => $this->reader->key($issue), 'title' => $issue->title, 'project_id' => $issue->project_id,
                'workflow_id' => $issue->workflow_id, 'status' => $issue->status,
                'status_name' => $this->workflows->find($issue->workflow_id)?->status($issue->status)['name'] ?? $issue->status,
                'category' => $issue->status_category, 'priority' => $issue->priority,
                'assignee_id' => $issue->assignee_id, 'assignee' => $names[(string) $issue->assignee_id] ?? null, 'work_package_id' => $issue->work_package_id,
            ];
        }

        return $facts;
    }

    public function matching(array $by): Builder
    {
        $query = Issue::query()->select('id');
        if (isset($by['assignee'])) {
            $by['assignee'] === 'none' ? $query->whereNull('assignee_id') : $query->where('assignee_id', $by['assignee']);
        }
        if (isset($by['priorities'])) {
            $query->whereIn('priority', $by['priorities']);
        }
        if (isset($by['text'])) {
            $query->where(function (Eloquent $any) use ($by): void {
                Contains::where($any, 'title', $by['text']);
                $any->orWhere(fn (Eloquent $q) => Contains::where($q, 'description', $by['text']))
                    ->orWhereIn('id', IssueComment::query()->where(fn (Eloquent $q) => Contains::where($q, 'body', $by['text']))->select('issue_id'));
            });
        }

        return $query->toBase();
    }

    public function rank(string $column): Builder
    {
        return Issue::query()->selectRaw("case priority when 'highest' then 1 when 'high' then 2 when 'normal' then 3 when 'low' then 4 else 5 end")->whereColumn('issues.id', $column)->toBase();
    }

    public function projectIds(User $user): ?array
    {
        return $this->access->projectIds($user);
    }

    public function may(User $user, string $permission, string $projectId): bool
    {
        return $this->access->may($user, $permission, $projectId);
    }

    public function move(string $id, string $status, User $actor): bool
    {
        try {
            $this->issues->move($id, $status, true, null, $actor);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function approved(string $id, string $workflow, string $way, string $from, string $to, User $by): void
    {
        $this->issues->approved($id, $workflow, $way, $from, $to, $by);
    }

    public function take(string $id, User $user, ?User $by = null): ?string
    {
        return DB::transaction(function () use ($id, $user, $by): ?string {
            // Two at the same moment: the second waits here and then sees who has it.
            $held = Issue::query()->lockForUpdate()->findOrFail($id)->assignee_id;
            if ($held === null) {
                $this->issues->change($id, ['assignee_id' => $user->id], null, null, $by ?? $user);
            }

            return $held === $user->id ? null : $held;
        }, 3);
    }

    public function assign(string $id, ?string $userId, User $actor, bool $quiet = false): void
    {
        $this->issues->change($id, ['assignee_id' => $userId], null, null, $actor, quiet: $quiet);
    }

    public function prioritize(string $id, string $priority, User $actor): void
    {
        $this->issues->change($id, ['priority' => $priority], null, null, $actor);
    }

    public function steps(string $id, User $user): array
    {
        $issue = Issue::query()->find($id);
        if ($issue === null) {
            return [];
        }
        $statuses = array_column($this->workflows->find($issue->workflow_id)->transitions ?? [], 'to', 'key');

        return array_map(fn (array $t): array => ['to' => $statuses[$t['key']], 'name' => $t['name']], $this->reader->steps($issue, $user));
    }

    public function time(?string $id, User $user): array
    {
        $issue = $id === null ? null : Issue::query()->find($id);

        return [
            'minutes' => $issue === null ? 0 : $this->times->sum($issue), 'book' => $this->times->open($user), 'today' => $this->times->today($user),
            'roles' => $issue === null ? [] : $this->times->roles($this->times->package($issue), $user),
        ];
    }

    public function book(string $id, string $date, int $minutes, ?string $note, ?string $jobRoleId, User $user): void
    {
        $issue = Issue::query()->findOrFail($id);
        $this->times->book($issue, $this->reader->key($issue), $date, $minutes, $note, $user, $jobRoleId);
    }

    public function attach(string $id, UploadedFile $file, User $actor): void
    {
        $this->issues->attach(Issue::query()->findOrFail($id), $file, $actor);
    }

    public function forget(string $id, string $written, string $title, User $author, ?string $label = null): void
    {
        $issue = Issue::query()->withTrashed()->find($id);
        if ($issue === null) {
            return;
        }
        app(IssueTimes::class)->retitle($issue, $written, $title, $label);
        $events = IssueEvent::query()->where('issue_id', $id)->where(fn ($q) => $q->where('field', 'title')->orWhere('field', 'like', 'field:%'))->get();
        $gone = ['title' => [$written]];
        foreach ($events as $event) {
            if ($event->actor_id === $author->id && $event->field !== 'title' && $event->new_value !== null) {
                $gone[$event->field][] = $event->new_value;
            }
        }
        foreach ($events as $event) {
            $keep = fn (?string $value): ?string => in_array($value, $gone[$event->field] ?? [], true) ? null : $value;
            $event->update(['old_value' => $keep($event->old_value), 'new_value' => $keep($event->new_value)]);
        }
        foreach ($this->fields->values([$id])[$id] ?? [] as $field => $values) {
            if (in_array(implode(',', $values), $gone["field:{$field}"] ?? [], true)) {
                CustomFieldValue::query()->where('issue_id', $id)->where('custom_field_id', $field)->delete();
            }
        }
        // Who was told of the task has its title in the notice.
        AppNotification::query()->where('subject_type', 'issues')->where('subject_id', $id)->get()
            ->filter(fn (AppNotification $n): bool => ($n->data['args']['title'] ?? null) === $written)->each(fn (AppNotification $n) => $n->delete());
        if ($issue->title === $written) {
            // Nobody worked on it: its age stays.
            $issue->timestamps = false;
            $issue->update(['title' => $title]);
        }
    }

    public function types(): array
    {
        return array_map(fn (IssueType $t): array => ['id' => $t->id, 'name' => $this->types->name($t)], $this->plain());
    }

    public function fields(): array
    {
        return array_values(array_map(fn (CustomField $f): array => ['id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'options' => array_values(array_map(fn (array $o): array => ['id' => $o['id'], 'name' => $o['name']], array_filter($f->options ?? [], fn (array $o): bool => $o['active'])))], array_filter($this->fields->all(), fn (CustomField $f): bool => $f->active)));
    }

    public function workflows(): array
    {
        // Also those a project uses instead.
        $ids = array_unique([...array_map(fn (IssueType $t): string => (string) $t->workflow_id, $this->plain()), ...IssueTypeProject::query()->whereNotNull('workflow_id')->get()->map(fn (IssueTypeProject $t): string => (string) $t->workflow_id)->all()]);
        $found = [];
        foreach ($ids as $id) {
            $workflow = $this->workflows->find($id);
            if ($workflow !== null) {
                $found[] = ['id' => $workflow->id, 'name' => $workflow->name, 'statuses' => array_map(fn (array $s): array => ['key' => $s['key'], 'name' => $s['name'], 'category' => $s['category']], $workflow->statuses)];
            }
        }

        return $found;
    }

    /** @return list<IssueType> */
    private function plain(): array
    {
        return array_values(array_filter($this->types->all(), fn (IssueType $t): bool => $t->active && $t->level === 0));
    }
}
