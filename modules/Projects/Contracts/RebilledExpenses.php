<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * Approved expenses of a project that its customer pays, answered by the module of expenses (S-1826). Without it
 * there are none.
 */
interface RebilledExpenses
{
    /**
     * What goes on the invoice for them, in minor units of the currency given.
     *
     * @return array{count: int, minor: int, other: int} counted ones and their sum; "other" are those in another currency
     */
    public function approved(string $projectId, string $currency): array;

    /**
     * The same for several projects.
     *
     * @param  list<string>  $projectIds
     * @return array<string, array{count: int, minor: int, other: int}> by project; one without any is missing
     */
    public function approvedOf(array $projectIds, string $currency): array;

    /**
     * Approved expenses the customer does not pay (S-1917): what they cost the company, in minor units of the currency
     * given. "counted" is the part from a day on, "other" are those in another currency, counted only, and "missing" those
     * of them from that day on: they should be in the cost.
     *
     * @param  list<string>  $projectIds
     * @param  string|null  $countedFrom  null when none counts
     * @param  string|null  $from  first and last day they were spent on; null for all
     * @return array<string, array{minor: int, counted: int, other: int, missing: int}> by project; one without any is missing
     */
    public function own(array $projectIds, string $currency, ?string $countedFrom, ?string $from = null, ?string $to = null): array;
}
