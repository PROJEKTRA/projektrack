<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Authorization\Permissions;
use App\Automation\AutomationSource;
use App\Models\User;
use Modules\Projects\Contracts\ProjectDirectory;

/** What absences bring to rules. The kind of an absence stays out: it can be about health. */
final class AbsenceAutomation extends AutomationSource
{
    public function __construct(private readonly ProjectDirectory $projects, private readonly Permissions $permissions) {}

    public function fields(string $trigger, User $user, ?string $projectId): array
    {
        return [
            ['key' => 'days', 'label' => 'automation:field.days', 'kind' => 'number', 'unit' => 2 * DayParts::HALF],
            // The kind of an absence is private: only for who may see reasons.
            ...($this->permissions->allows($user, 'absences.view_reasons') ? [['key' => 'type', 'label' => 'automation:field.type', 'kind' => 'choices', 'options' => array_map(fn (string $t): array => ['value' => $t, 'text' => (string) __("absences:type.{$t}")], array_keys(AbsenceRequest::TYPES))]] : []),
            ...($projectId === null ? [['key' => 'project', 'label' => 'automation:field.project', 'kind' => 'choices', 'options' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $this->projects->all())]] : []),
        ];
    }

    public function triggers(): array
    {
        return array_map(fn (string $what): array => ['key' => "absences.{$what}", 'label' => "absences:auto.{$what}", 'items' => null, 'permission' => 'absences.approve', 'settings' => [], 'values' => ['absence.person', 'absence.from', 'absence.to']], ['requested', 'approved', 'rejected', 'cancelled']);
    }

    public function templates(): array
    {
        return [['name' => 'absences:auto.template.rejected', 'hint' => 'absences:auto.template.rejected_hint', 'content' => ['trigger' => 'absences.rejected', 'on' => [], 'query' => '', 'steps' => [
            ['do' => 'automation.notify', 'settings' => ['to' => [], 'text' => (string) __('absences:auto.template.rejected_text')]],
        ]]]];
    }
}
