<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Modules\TenantModules;
use Modules\Timesheets\Contracts\CompanyDays;
use Modules\Timesheets\Domain\WeekdaysOnly;

/** The working days of the company by its holidays, its own days off and its usual week (S-1918). */
final readonly class DaysOfCompany implements CompanyDays
{
    public function __construct(private WorkCalendar $calendar, private TenantModules $modules) {}

    public function workingDays(string $from, string $to): array
    {
        return $this->modules->isEnabled('absences') ? $this->calendar->companyDays($from, $to) : (new WeekdaysOnly)->workingDays($from, $to);
    }
}
