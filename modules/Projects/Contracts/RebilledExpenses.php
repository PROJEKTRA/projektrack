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
}
