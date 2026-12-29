<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

use App\Models\User;

/** A client was set to inactive. Told inside the transaction, so that what other modules close with it holds or fails with it. */
final readonly class ClientArchived
{
    public function __construct(public string $companyId, public User $actor) {}
}
