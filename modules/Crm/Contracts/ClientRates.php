<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/**
 * The hourly rates in force for a client, shown on the client page (S-1721). Without a rates module there are none.
 */
interface ClientRates
{
    /**
     * @return array{rows: list<array{role: string, rate: string, currency: string, level: string}>, add_url: string}|null null for who may not see rates
     */
    public function of(string $companyId, User $user): ?array;
}
