<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Models\User;

/** Somebody who manages people deactivated a person. Raised inside the transaction. */
final readonly class PersonLeft
{
    public function __construct(public User $person, public User $by) {}
}
