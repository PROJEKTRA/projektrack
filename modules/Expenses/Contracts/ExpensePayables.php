<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Contracts;

use App\Models\User;

/**
 * What a module that makes transfer files may ask of expenses (S-1730): the approved expenses of people that are not
 * paid back yet, per person and currency, with the account of the person when there is one. It never reads the tables of expenses.
 *
 * @phpstan-type Payable array{user_id: string, name: string, currency: string, amount_minor: int, count: int, holder: string|null, iban: string|null, country: string|null, changed: bool, since: string|null}
 */
interface ExpensePayables
{
    /** Whether the user may pay back expenses at all. */
    public function allowed(User $by): bool;

    /**
     * The user must be allowed to pay back; the expenses are the ones the user decides on.
     *
     * @param  bool  $withIban  the accounts are decrypted only for the one who makes the file, never for a screen
     * @return list<Payable>
     */
    public function open(User $by, bool $withIban = false): array;
}
