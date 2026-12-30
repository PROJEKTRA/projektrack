<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;

/**
 * Whom a person stands in for today when time and expenses are decided on (S-1844), and approvals of rules (S-2001). The core never reads
 * absences; the module that keeps them answers.
 */
interface StandIns
{
    /** @return list<StandIn> */
    public function of(User $deputy): array;

    /** @return list<StandIn> those the deputy could decide for after setting up a second factor */
    public function behindSecondFactor(User $deputy): array;
}
