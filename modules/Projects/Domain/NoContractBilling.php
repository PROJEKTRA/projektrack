<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Modules\Projects\Contracts\ContractBilling;

/** Without an invoicing module nothing is offered. */
final class NoContractBilling implements ContractBilling
{
    public function setUpUrls(array $contractIds, User $user): array
    {
        return [];
    }
}
