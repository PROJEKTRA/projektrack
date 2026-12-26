<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\User;
use App\Support\Lists;
use Modules\Projects\Contracts\ProjectDates;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * What an absence meets (PRD-ABS-06): people of the same projects who are
 * away as well, milestones and sprints. It warns and never refuses. The times are only there for hours of one day.
 *
 * @phpstan-type Conflict array{kind: string, name: string, project: string|null, from: string, to: string, from_time?: string|null, to_time?: string|null, waiting: bool}
 */
final class Conflicts
{
    private const int MOST = 50;

    public function __construct(
        private readonly Absences $absences,
        private readonly ProjectMemberships $memberships,
        private readonly ProjectDates $dates,
        private readonly ProjectDirectory $projects,
        private readonly Permissions $permissions,
    ) {}

    /** @return list<Conflict> as the viewer may know them, by date */
    public function of(User $viewer, User $person, string $from, string $to): array
    {
        $projects = $this->memberships->projectIds($person);
        if ($projects === []) {
            return [];
        }
        $found = [];
        $team = Lists::strings($this->absences->visibleTo($viewer)->whereIn('id', array_diff($this->memberships->membersOf($projects), [$person->id]))->pluck('id'));
        $away = AbsenceRequest::query()->whereIn('user_id', $team)->whereIn('status', AbsenceRequest::LIVE)->whereIn('type', AbsenceRequest::awayTypes())
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->orderBy('start_date')->orderBy('id')->limit(self::MOST)->get();
        $names = User::query()->whereIn('id', $away->pluck('user_id'))->get()->keyBy('id');
        foreach ($away as $request) {
            $waiting = $request->status === 'requested';
            // A request nobody decided on yet is between the person and who decides.
            if (! $waiting || $request->user_id === $viewer->id || $this->absences->mayDecideOn($viewer, $request->user_id)) {
                $found[] = ['kind' => 'person', 'name' => $names->get($request->user_id)->name ?? '', 'project' => null, 'from' => $request->start_date->toDateString(), 'to' => $request->end_date->toDateString(), ...($request->from_time === null ? [] : ['from_time' => $request->from_time, 'to_time' => $request->to_time]), 'waiting' => $waiting];
            }
        }

        $own = $this->memberships->projectIds($viewer);
        $known = array_values(array_filter($projects, fn (string $id): bool => in_array($id, $own, true) || $this->permissions->allows($viewer, 'projects.view', $id)));
        $titles = $this->projects->projects($known);
        foreach (array_slice($this->dates->between($viewer, $known, $from, $to), 0, self::MOST) as $date) {
            $found[] = ['kind' => $date['kind'], 'name' => $date['name'], 'project' => $titles[$date['project_id']]['name'] ?? null, 'from' => $date['from'], 'to' => $date['to'], 'waiting' => false];
        }
        usort($found, fn (array $a, array $b): int => [$a['from'], $a['name']] <=> [$b['from'], $b['name']]);

        return $found;
    }
}
