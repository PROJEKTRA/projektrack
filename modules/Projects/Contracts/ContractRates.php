<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * The hourly rates in force in each contract, shown in the contract dialog (S-1721). Without a rates module
 * there are none.
 */
interface ContractRates
{
    /**
     * @param  list<string>  $contractIds  contracts of the project
     * @return array<string, array{rows: list<array{role: string, rate: string, currency: string, level: string}>, add_url: string}> by contract; empty for who may not see rates
     */
    public function forContracts(string $projectId, string $companyId, array $contractIds, User $user): array;
}
