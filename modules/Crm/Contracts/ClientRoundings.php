<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/** The rounding of billed time a client has of its own, shown on its page (S-1836). The projects module answers. */
interface ClientRoundings
{
    /**
     * @return array{rounding_minutes: int|null, minimum_minutes: int|null, company: array{rounding: int, minimum: int}, steps: list<int>, url: string}|null null for who may not set it
     */
    public function of(string $companyId, User $user): ?array;
}
