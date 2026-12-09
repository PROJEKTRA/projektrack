<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * Told by time tracking after approvals; warns at the thresholds of the budget.
 */
interface BudgetWatch
{
    /** @param callable(): int $minutes asked once nobody else changes the contract */
    public function approved(string $contractId, callable $minutes): void;
}
