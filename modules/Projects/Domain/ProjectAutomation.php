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
        return [['key' => 'projects.budget', 'label' => 'projects:auto.budget', 'items' => null, 'permission' => 'projects.budget.view', 'settings' => [
            ['key' => 'reached', 'label' => 'projects:auto.reached', 'kind' => 'choice', 'required' => false, 'options' => array_map(fn (int $p): array => ['value' => (string) $p, 'text' => "{$p} %"], Budgets::THRESHOLDS)],
        ], 'values' => ['budget.contract', 'budget.percent', 'budget.project']]];
    }
}
