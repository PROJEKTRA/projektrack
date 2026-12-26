<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Automation\AutomationSource;

/** What projects bring to rules. */
final class ProjectAutomation extends AutomationSource
{
    public function triggers(): array
    {
        $budget = fn (string $key, string $label, string $permission): array => ['key' => $key, 'label' => $label, 'items' => null, 'permission' => $permission, 'settings' => [
            ['key' => 'reached', 'label' => 'projects:auto.reached', 'kind' => 'choice', 'required' => false, 'options' => array_map(fn (int $p): array => ['value' => (string) $p, 'text' => "{$p} %"], Budgets::THRESHOLDS)],
        ], 'values' => ['budget.contract', 'budget.percent', 'budget.project']];

        return [$budget('projects.budget', 'projects:auto.budget', 'projects.budget.view'), $budget('projects.budget_money', 'projects:auto.budget_money', 'rates.view_sales')];
    }
}
