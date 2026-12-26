<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/** The look the documents of a client have, shown on its page (S-1853). The invoicing module answers. */
interface ClientLooks
{
    /** @return array{value: string, options: list<array{value: string, text: string}>, follows: string|null, url: string}|null null for who may not choose it, and while there is nothing to choose */
    public function of(string $companyId, User $user): ?array;
}
