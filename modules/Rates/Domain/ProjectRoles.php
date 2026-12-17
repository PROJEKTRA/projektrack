<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Support\Lists;
use Modules\Timesheets\Contracts\BookingRoles;

final class ProjectRoles implements BookingRoles
{
    public function of(string $userId, string $projectId): array
    {
        // The job given first is the one taken where none is said.
        $ids = Lists::strings(ProjectJobRole::query()->where('project_id', $projectId)->where('user_id', $userId)->orderBy('id')->pluck('job_role_id'));
        $names = $this->names($ids);

        return array_map(fn (string $id): array => ['id' => $id, 'name' => $names[$id] ?? ''], $ids);
    }

    public function names(array $ids): array
    {
        $names = [];
        foreach (JobRole::query()->whereIn('id', array_values(array_unique(array_filter($ids))))->get(['id', 'tenant_id', 'name']) as $role) {
            $names[$role->id] = $role->name;
        }

        return $names;
    }
}
