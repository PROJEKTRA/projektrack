<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use Modules\Timesheets\Contracts\DaysOff;

final class NoDaysOff implements DaysOff
{
    public function between(string $userId, string $from, string $to): array
    {
        return [];
    }
}
