<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Contracts;

use App\Models\User;

/**
 * Hourly rates of job roles for quotes, and the agreed rate of a work package
 * made from one (S-0995, S-0997).
 */
interface RoleRates
{
    /**
     * Every job role with the rates of the day in one currency: its own, else
     * the one of the company; null where there is none or no exchange rate.
     * With a client, the rates agreed with that client come first (S-1751).
     * A retired role is listed with its flag: it is offered for no new line (S-1721).
     *
     * @return list<array{id: string, name: string, sales: string|null, cost: string|null, retired: bool}> by name
     */
    public function roles(string $currency, string $date, ?string $companyId = null): array;

    /**
     * Holds these roles until the end of the transaction, so none is deleted while a line names it (S-1746).
     *
     * @param  list<string>  $roleIds
     * @return list<string> those that exist
     */
    public function hold(array $roleIds): array;

    /** The sales rate agreed for a work package from a day on; the caller checks the permissions. */
    public function agree(string $workPackageId, string $rate, string $currency, string $from, User $actor): void;
}
