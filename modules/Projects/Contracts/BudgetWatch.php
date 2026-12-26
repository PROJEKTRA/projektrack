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
    /** @param callable(): int $minutes asked once nobody else changes the contract */
    public function approved(string $contractId, callable $minutes): void;

    /** The money used in a project changed: expenses were approved, or time got its value later. */
    public function spent(string $projectId): void;
}
