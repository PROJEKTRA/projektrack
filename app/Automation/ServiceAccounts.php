<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use App\Models\User;

/** Accounts that belong to nobody and that rules of the company can run as (S-2006). */
interface ServiceAccounts
{
    /** The account while rules may run as it; null when its module is off or it was removed. */
    public function usable(string $id): ?User;

    /** Whether the person may write steps for the account: with the right for it, and every right the account has. */
    public function may(User $actor, User $account): bool;

    /** @return list<array{id: string, name: string}> those the person may let a rule run as */
    public function for(User $actor): array;
}
