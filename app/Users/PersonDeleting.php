<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Models\User;

/** An account is about to be deleted. Raised inside the transaction: a module that still needs it throws a ValidationException for "user". */
final readonly class PersonDeleting
{
    public function __construct(public User $person) {}
}
