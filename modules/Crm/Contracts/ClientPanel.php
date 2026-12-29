<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/** What another module shows on the page of a client, such as the accounts of its contacts (S-1893). */
interface ClientPanel
{
    /** @return array<string, mixed>|null null for who may not see it */
    public function of(string $companyId, User $user): ?array;
}
