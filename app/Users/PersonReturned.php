<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Models\User;
use Carbon\CarbonInterface;

/** A deactivated person is active again. Raised inside the transaction (S-1782). */
final readonly class PersonReturned
{
    public function __construct(public User $person, public CarbonInterface $left, public User $by) {}
}
