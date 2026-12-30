<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/** The working days of the company, for what belongs to nobody in particular, such as the plan of a project (S-1918). The absence module answers. */
interface CompanyDays
{
    /** @return list<string> (Y-m-d) without public holidays and days off of the company; both ends included */
    public function workingDays(string $from, string $to): array;
}
