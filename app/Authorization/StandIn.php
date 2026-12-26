<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;

/** Somebody who is away and whom another person stands in for until a day (S-1844). */
final readonly class StandIn
{
    public function __construct(public User $person, public string $until) {}
}
