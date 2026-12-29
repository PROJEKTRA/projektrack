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
        $trigger = fn (string $what, string ...$values): array => ['key' => "timesheets.{$what}", 'label' => "timesheets:auto.{$what}", 'items' => null, 'permission' => 'timesheets.approve', 'settings' => [], 'values' => [...array_values($values), 'week.from', 'week.to', 'week.hours']];

        // Who decided set it off; whose time it is stands beside it (S-1887).
        return [$trigger('submitted'), $trigger('approved', 'week.person'), $trigger('rejected', 'week.person')];
    }
}
