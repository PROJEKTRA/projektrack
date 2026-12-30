<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;

/** Without absences nobody stands in for anybody. */
final class NoStandIns implements StandIns
{
    public function of(User $deputy): array
    {
        return [];
    }

    public function behindSecondFactor(User $deputy): array
    {
        return [];
    }
}
