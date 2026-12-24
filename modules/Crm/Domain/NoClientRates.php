<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Models\User;
use Modules\Crm\Contracts\ClientRates;

final class NoClientRates implements ClientRates
{
    public function of(string $companyId, User $user): ?array
    {
        return null;
    }
}
