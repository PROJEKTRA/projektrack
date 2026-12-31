<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * Public holidays where a person works, without days off of the company.
 * The absences module rebinds this.
 */
interface PublicHolidays
{
    /** @param string|null $userId null for the region of the company */
    public function isHoliday(?string $userId, string $date): bool;

    /** @return list<string> the same for the region of the company and many days, read once */
    public function ofCompany(string $from, string $to): array;
}
