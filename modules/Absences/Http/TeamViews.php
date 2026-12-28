<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Models\User;
use App\SavedViews\ListSource;
use App\SavedViews\MovingMonth;
use App\Users\Departments;
use Illuminate\Validation\Rule;
use Modules\Absences\Domain\TeamCalendar;

/** The team calendar under a name, with project, department, view and month (S-1852). */
final class TeamViews extends ListSource
{
    public function __construct(private readonly TeamCalendar $team) {}

    public function list(): string
    {
        return 'team_calendar';
    }

    public function module(): string
    {
        return 'absences';
    }

    public function scope(): string
    {
        return 'absences:read';
    }

    public function may(User $user, string $of): bool
    {
        return $of === '' && $user->can('absences.request');
    }

    public function fit(array $given, User $user, string $of): array
    {
        $kept = self::keeping($given, ['month' => [MovingMonth::RULE], 'view' => [Rule::in(['quarter', 'year'])], 'project_id' => ['ulid'], 'department_id' => ['ulid']]);
        if (($kept['month'] ?? '') === 'this') {
            // As without one.
            unset($kept['month']);
        }
        if (isset($kept['project_id']) && ! in_array($kept['project_id'], array_column($this->team->projects($user), 'id'), true)) {
            unset($kept['project_id']);
        }
        if (isset($kept['department_id']) && Departments::chosen($kept['department_id'], $this->team->departments($user)) === null) {
            unset($kept['department_id']);
        }

        return $kept;
    }

    public function url(array $address, string $of): string
    {
        return route('absences.team', $address, false);
    }

    /** No number that means something: a calendar is not on the dashboard. */
    public function count(array $address, User $user): ?int
    {
        return null;
    }
}
