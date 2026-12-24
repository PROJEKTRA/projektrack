<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Contracts;

use App\Models\User;

/**
 * What a module that sees the payments of the bank may ask of expenses (S-1728): the approved expenses that are
 * not paid back, whose account a payment went to, and marking them paid back or taking that mark back. The user
 * must be allowed to pay back, and only expenses the user decides on are seen. No account number leaves here.
 *
 * @phpstan-type Unpaid array{id: string, user_id: string, name: string, holder: string|null, amount_minor: int, approved_on: string}
 * @phpstan-type Paid array{expense_id: string, payment_id: string, amount_minor: int}
 */
interface ExpensePayouts
{
    /** Whether the user may pay back expenses at all. */
    public function allowed(User $by): bool;

    /** @return list<Unpaid> in this currency, the first approved first */
    public function unpaid(User $by, string $currency): array;

    /**
     * Which people saved these accounts.
     *
     * @param  list<string>  $ibans
     * @return array<string, list<string>> user ids by IBAN without spaces
     */
    public function owners(array $ibans, User $by): array;

    /**
     * Marks exactly these expenses as paid back, all or none: each one still approved and open, in this currency,
     * and together exactly the total in minor units.
     *
     * @param  list<string>  $ids
     * @return list<Paid>
     */
    public function pay(array $ids, string $currency, int $totalMinor, string $on, string $reference, User $by): array;

    /**
     * Takes these marks back. A mark that was removed meanwhile is skipped, a newer one of the same expense stays.
     *
     * @param  array<string, string>  $payments  the payment id by expense id, as "pay" gave them
     */
    public function unpay(array $payments, string $reason, User $by): void;
}
