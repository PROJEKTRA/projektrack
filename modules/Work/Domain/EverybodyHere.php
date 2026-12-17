<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use Modules\Work\Contracts\Availability;

final class EverybodyHere implements Availability
{
    public function awayUntil(array $userIds): array
    {
        return [];
    }
}
