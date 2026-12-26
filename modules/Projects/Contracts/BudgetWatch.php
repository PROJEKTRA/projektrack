<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * Told after approvals; warns at the thresholds of the budgets of a contract.
 */
interface BudgetWatch
{
    /**
     * @param  callable(): int  $minutes  asked once nobody else changes the contract
     * @param  list<string>  $days  Y-m-d, the days of the time approved; without any the hours of roles are looked at as of today
     */
    public function approved(string $contractId, callable $minutes, array $days = []): void;

    /** The money used in a project changed: expenses were approved, or time got its value later. */
    public function spent(string $projectId): void;
}
