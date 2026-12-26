<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\TemplatePart;
use Modules\Projects\Contracts\TemplateTools;
use Modules\Workflow\Contracts\Workflows;

/**
 * Tasks, the workflows they run on and the board in a project template (PRD-PROJ-08, S-1758).
 *
 * "workflows" says for a shipped type, or "*" for all the company has not put on a workflow of its own,
 * a shipped workflow by its name or one of the company by its id. Columns name statuses by their keys.
 */
final class TasksInTemplate implements TemplatePart
{
    private const int MOST = 300;

    /** Workflows that ship, by the name a template uses. */
    private const array SHIPPED = ['simple', 'kanban', 'scrum', 'software', 'content'];

    public function __construct(private readonly Access $access, private readonly Issues $issues, private readonly IssueTypes $types, private readonly Boards $boards, private readonly Workflows $workflows) {}

    public function apply(array $data, string $projectId, array $refs, TemplateTools $tools, User $actor): array
    {
        if ($this->access->may($actor, 'work.boards.manage', $projectId)) {
            $this->flows($data['workflows'] ?? null, $projectId, $actor);
            $kind = in_array($data['board'] ?? null, Board::KINDS, true) ? $data['board'] : null;
            $columns = $this->columns($data['columns'] ?? null, $projectId, $tools);
            if ($kind !== null || $columns !== null) {
                $this->boards->save($projectId, $kind ?? 'kanban', $columns, $actor);
            }
        }
        if (! $this->access->may($actor, 'work.create', $projectId)) {
            return [];
        }
        $types = [];
        foreach ($this->types->offered($projectId) as $type) {
            $types[$type->standard ?? ''] = $type->id;
        }
        $made = [];
        foreach (TemplateTools::rows($data['tasks'] ?? null, self::MOST) as $row) {
            $title = $tools->text($row['title'] ?? null, 255);
            $type = $types[is_string($row['type'] ?? null) ? $row['type'] : 'task'] ?? $types['task'] ?? null;
            if ($title === null || $type === null) {
                continue;
            }
            $package = $refs[TemplateTools::ref($row['package'] ?? null) ?? ''] ?? '';
            $parent = $made[TemplateTools::ref($row['parent'] ?? null) ?? ''] ?? null;
            [$start, $end, $minutes] = [$tools->day($row['start'] ?? null), $tools->day($row['end'] ?? null), $row['minutes'] ?? null];
            try {
                $issue = $this->issues->create($projectId, [
                    'title' => $title, 'description' => $tools->text($row['description'] ?? null, 50000), 'issue_type_id' => $type, 'parent_id' => $parent === null ? null : substr($parent, 6),
                    'work_package_id' => str_starts_with($package, 'package:') ? substr($package, 8) : null,
                    'priority' => is_string($row['priority'] ?? null) && in_array($row['priority'], Issue::PRIORITIES, true) ? $row['priority'] : 'normal',
                    'start_date' => $start !== null && $end !== null && $end < $start ? $end : $start, 'due_date' => $end,
                    'estimate_minutes' => is_int($minutes) && $minutes > 0 && $minutes <= 6000000 ? $minutes : null,
                ], array_values(array_filter(array_map(fn (string $l): ?string => $tools->text($l, 40), Lists::strings(is_array($row['labels'] ?? null) ? array_slice($row['labels'], 0, 20) : [])), is_string(...))), $actor);
            } catch (ValidationException) {
                // What does not fit here, for example a sub-task without its task.
                continue;
            }
            $ref = TemplateTools::ref($row['ref'] ?? null);
            if ($ref !== null) {
                $made[$ref] ??= "issue:{$issue->id}";
            }
        }

        return $made;
    }

    public function take(string $projectId, array &$refs, TemplateTools $tools, User $actor): array
    {
        // Names of columns and workflows are told only to those who see the board.
        if (! $this->access->may($actor, 'work.view', $projectId)) {
            return [];
        }
        $tasks = [];
        $tools->left['tasks'] = max(0, Issue::query()->where('project_id', $projectId)->count() - self::MOST);
        // Tasks before sub-tasks, so none that goes along loses what it hangs on as long as those fit.
        $issues = Issue::query()->where('project_id', $projectId)->orderByRaw('CASE WHEN parent_id IS NULL THEN 0 ELSE 1 END')->orderBy('rank')->limit(self::MOST)->with('labels')->get();
        $level = fn (Issue $i): int => $this->types->find($i->issue_type_id)->level ?? 0;
        $n = 0;
        // What is above comes first, or there would be nothing to hang the others on.
        foreach ($issues->sortBy('rank')->sortByDesc($level) as $i) {
            $refs["issue:{$i->id}"] = 't'.(++$n);
            $tasks[] = [
                'ref' => "t{$n}", 'title' => $i->title, 'description' => $i->description, 'type' => $this->types->find($i->issue_type_id)->standard ?? 'task',
                'parent' => $i->parent_id === null ? null : $refs["issue:{$i->parent_id}"] ?? null, 'package' => $i->work_package_id === null ? null : $refs["package:{$i->work_package_id}"] ?? null,
                'priority' => $i->priority, 'start' => $tools->number($i->start_date?->toDateString()), 'end' => $tools->number($i->due_date?->toDateString()),
                'minutes' => $i->estimate_minutes, 'labels' => Lists::strings($i->labels->pluck('name')),
            ];
        }

        $flows = [];
        foreach ($this->types->ownOf($projectId) as $typeId => $own) {
            $standard = $this->types->find($typeId)?->standard;
            if ($standard !== null && $own->workflow_id !== null) {
                $flows[$standard] = $own->workflow_id;
            }
        }
        $columns = array_map(fn (array $c): array => [
            'name' => $c['name'], 'limit' => $c['limit'], 'statuses' => array_values(array_unique(array_map(fn (string $s): string => explode('.', $s, 2)[1] ?? '', $c['statuses']))),
        ], Board::query()->where('project_id', $projectId)->first()->columns ?? []);

        return ['board' => $this->boards->kind($projectId), 'workflows' => (object) $flows, 'columns' => $columns, 'tasks' => $tasks];
    }

    /** Put the types of the project on the workflows of the template, those that are here. */
    private function flows(mixed $wanted, string $projectId, User $actor): void
    {
        if (! is_array($wanted) || $wanted === []) {
            return;
        }
        $usual = $this->workflows->standard('simple')->id;
        foreach ($this->types->all() as $type) {
            $flow = $wanted[$type->standard ?? ''] ?? ($type->workflow_id === $usual ? $wanted['*'] ?? null : null);
            if (! is_string($flow)) {
                continue;
            }
            $id = in_array($flow, self::SHIPPED, true) ? $this->workflows->standard($flow)->id : (Str::isUlid($flow) ? $this->workflows->find(strtolower($flow))?->id : null);
            if ($id !== null) {
                $this->types->saveFor($projectId, $type->id, true, $id, $actor);
            }
        }
    }

    /** @return non-empty-list<array{name: string, statuses: list<string>, limit: int|null}>|null */
    private function columns(mixed $wanted, string $projectId, TemplateTools $tools): ?array
    {
        $left = array_keys($this->boards->statuses($projectId));
        $columns = [];
        foreach (TemplateTools::rows($wanted, 30) as $row) {
            $name = $tools->text($row['name'] ?? null, 60);
            $keys = Lists::strings(is_array($row['statuses'] ?? null) ? array_slice($row['statuses'], 0, 100) : []);
            // The same key in two workflows is one status for the board; each stands in one column.
            $statuses = array_values(array_filter($left, fn (string $s): bool => in_array(explode('.', $s, 2)[1] ?? '', $keys, true)));
            if ($name === null || $statuses === []) {
                continue;
            }
            $left = array_values(array_diff($left, $statuses));
            $limit = $row['limit'] ?? null;
            $columns[] = ['name' => $name, 'statuses' => $statuses, 'limit' => is_int($limit) && $limit >= 1 && $limit <= 999 ? $limit : null];
        }

        return $columns === [] ? null : $columns;
    }
}
