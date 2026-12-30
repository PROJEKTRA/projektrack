<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Contracts;

use App\Models\User;

/** Approved expenses for whoever compares them with an invoice of a supplier (S-1833). */
interface ExpenseCosts
{
    /** Whether the user may read the expenses of everybody. */
    public function visible(User $by): bool;

    /**
     * Those of exactly this amount with tax, spent from the first to the last day.
     *
     * @param  list<string>  $also  ids that are given whatever their amount, day and state
     * @return list<array{id: string, spent_on: string, person: string, description: string, amount_minor: int, currency: string}> nothing for who may not read them
     */
    public function alike(User $by, int $minor, string $currency, string $from, string $to, array $also = []): array;

    /**
     * Those of these expenses that are approved and that the customer pays.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function passedOn(array $ids): array;
}
