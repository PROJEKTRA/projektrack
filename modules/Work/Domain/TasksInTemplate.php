<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\TemplatePart;
use Modules\Projects\Contracts\TemplateTools;

/**
 * Tasks and the kind of board in a project template (PRD-PROJ-08).
 */
final class TasksInTemplate implements TemplatePart
{
    private const int MOST = 300;

    public function __construct(private readonly Access $access, private readonly Issues $issues, private readonly IssueTypes $types, private readonly Boards $boards) {}

    public function apply(array $data, string $projectId, array $refs, TemplateTools $tools, User $actor): array
    {
        if (in_array($data['board'] ?? null, ['kanban', 'scrum'], true) && $this->access->may($actor, 'work.boards.manage', $projectId)) {
            $this->boards->save($projectId, $data['board'], null, $actor);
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
        $tasks = [];
        if ($this->access->may($actor, 'work.view', $projectId)) {
            $issues = Issue::query()->where('project_id', $projectId)->orderBy('rank')->limit(self::MOST)->with('labels')->get();
            $level = fn (Issue $i): int => $this->types->find($i->issue_type_id)->level ?? 0;
            $n = 0;
            // What is above comes first, or there would be nothing to hang the others on.
            foreach ($issues->sortByDesc($level) as $i) {
                $refs["issue:{$i->id}"] = 't'.(++$n);
                $tasks[] = [
                    'ref' => "t{$n}", 'title' => $i->title, 'description' => $i->description, 'type' => $this->types->find($i->issue_type_id)->standard ?? 'task',
                    'parent' => $i->parent_id === null ? null : $refs["issue:{$i->parent_id}"] ?? null, 'package' => $i->work_package_id === null ? null : $refs["package:{$i->work_package_id}"] ?? null,
                    'priority' => $i->priority, 'start' => $tools->number($i->start_date?->toDateString()), 'end' => $tools->number($i->due_date?->toDateString()),
                    'minutes' => $i->estimate_minutes, 'labels' => Lists::strings($i->labels->pluck('name')),
                ];
            }
        }

        return ['board' => $this->boards->kind($projectId), 'tasks' => $tasks];
    }
}
