<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Modules\Projects\Contracts\ContractRates;

final class NoContractRates implements ContractRates
{
    public function forContracts(string $projectId, string $companyId, array $contractIds, User $user): array
    {
        return [];
    }

    public function missing(string $projectId, string $companyId, array $packageIds, array $contractIds, array $userIds, User $user): ?string
    {
        return null;
    }
}
