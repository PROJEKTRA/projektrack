<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * What the invoicing module offers at a contract (S-1722). The project page does not know how invoices work.
 */
interface ContractBilling
{
    /**
     * Where a monthly invoice can be set up, for the contracts that can have one and have none yet.
     * Empty where the person may not make invoices.
     *
     * @param  list<string>  $contractIds
     * @return array<string, string> address by contract id
     */
    public function setUpUrls(array $contractIds, User $user): array;
}
