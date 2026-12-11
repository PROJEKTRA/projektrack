<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Automation\AutomationSource;

/** What the timesheet brings to rules. */
final class TimesheetAutomation extends AutomationSource
{
    public function triggers(): array
    {
        return [['key' => 'timesheets.submitted', 'label' => 'timesheets:auto.submitted', 'items' => null, 'permission' => 'timesheets.approve', 'settings' => [], 'values' => ['week.from', 'week.to', 'week.hours']]];
    }
}
