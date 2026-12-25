<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Automation\AutomationSource;
use App\Models\User;
use Modules\Projects\Contracts\ProjectDirectory;

/** What the timesheet brings to rules. */
final class TimesheetAutomation extends AutomationSource
{
    public function __construct(private readonly ProjectDirectory $projects) {}

    public function fields(string $trigger, User $user, ?string $projectId): array
    {
        return [
            ['key' => 'hours', 'label' => 'automation:field.hours', 'kind' => 'number', 'unit' => 60],
            ...($projectId === null ? [['key' => 'project', 'label' => 'automation:field.project', 'kind' => 'choices', 'options' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $this->projects->all())]] : []),
        ];
    }

    public function triggers(): array
    {
        return [['key' => 'timesheets.submitted', 'label' => 'timesheets:auto.submitted', 'items' => null, 'permission' => 'timesheets.approve', 'settings' => [], 'values' => ['week.from', 'week.to', 'week.hours']]];
    }
}
