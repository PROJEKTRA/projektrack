<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Automation\AutomationSource;

/** What absences bring to rules. The kind of an absence stays out: it can be about health. */
final class AbsenceAutomation extends AutomationSource
{
    public function triggers(): array
    {
        return array_map(fn (string $what): array => ['key' => "absences.{$what}", 'label' => "absences:auto.{$what}", 'items' => null, 'permission' => 'absences.approve', 'settings' => [], 'values' => ['absence.person', 'absence.from', 'absence.to']], ['requested', 'approved']);
    }
}
