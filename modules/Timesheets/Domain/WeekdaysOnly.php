<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use Modules\Timesheets\Contracts\CompanyDays;

/** Without the absence module every day from Monday to Friday is a working day. */
final class WeekdaysOnly implements CompanyDays
{
    public function workingDays(string $from, string $to): array
    {
        return (new NoDaysOff)->workingDays('', $from, $to);
    }
}
