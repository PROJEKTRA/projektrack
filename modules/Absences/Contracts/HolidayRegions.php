<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Contracts;

/**
 * Days on which nobody works, by region, for a module that counts working time of its own (S-1899). Ask it only while
 * the module Absences is on: without it a company keeps no region and no days.
 */
interface HolidayRegions
{
    /** @return list<string> keys of regions; "none" has no public holidays. Their names are the texts "absences:region.<key>" */
    public function regions(): array;

    /**
     * Public holidays of the region, and with $companyDays the days on which the company is closed.
     *
     * @return list<string> dates as Y-m-d
     */
    public function daysOff(string $region, string $from, string $to, bool $companyDays): array;
}
