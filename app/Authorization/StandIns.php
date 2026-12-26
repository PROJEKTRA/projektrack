<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;

/**
 * Whom a person stands in for today when time and expenses are decided on (S-1844). The core never reads
 * absences; the module that keeps them answers.
 */
interface StandIns
{
    /** @return list<StandIn> */
    public function of(User $deputy): array;
}
