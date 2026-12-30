<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Contracts;

use App\Models\User;

/** For a module that prepares a quote for a person (S-1892). Nothing is sent. The caller checks the permissions. */
interface DraftsQuotes
{
    /**
     * A draft in the currency of the client, with fixed prices without tax.
     *
     * @param  list<array{description: string, quantity: string, unit: string, unit_price: string}>  $lines
     * @return string its id
     */
    public function draft(string $companyId, string $title, array $lines, User $actor): string;
}
