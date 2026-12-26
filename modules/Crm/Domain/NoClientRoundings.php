<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Models\User;
use Modules\Crm\Contracts\ClientRoundings;

final class NoClientRoundings implements ClientRoundings
{
    public function of(string $companyId, User $user): ?array
    {
        return null;
    }
}
