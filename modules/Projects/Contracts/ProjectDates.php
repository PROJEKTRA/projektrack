<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;
use App\Modules\TenantModules;
use Closure;

/**
 * What falls into a period in some projects, such as milestones and sprints
 * (PRD-ABS-06). Modules register what they know; who asks has checked that
 * the viewer belongs to the projects or may see them.
 *
 * @phpstan-type Date array{kind: string, name: string, project_id: string, from: string, to: string}
 * @phpstan-type Find Closure(User, list<string>, string, string): list<Date>
 */
final class ProjectDates
{
    /** @var array<string, Find> by module */
    private array $finders = [];

    /** @param Find $find */
    public function add(string $module, Closure $find): void
    {
        $this->finders[$module] = $find;
    }

    /**
     * @param  list<string>  $projectIds
     * @return list<Date>
     */
    public function between(User $viewer, array $projectIds, string $from, string $to): array
    {
        $found = [];
        foreach ($projectIds === [] ? [] : $this->finders as $module => $find) {
            if (app(TenantModules::class)->isEnabled($module)) {
                $found = [...$found, ...$find($viewer, $projectIds, $from, $to)];
            }
        }

        return $found;
    }
}
