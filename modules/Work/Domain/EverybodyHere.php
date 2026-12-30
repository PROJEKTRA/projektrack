<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use Modules\Work\Contracts\Availability;
use Modules\Work\Contracts\Cover;

final class EverybodyHere implements Availability, Cover
{
    public function today(?array $userIds = null): array
    {
        return [];
    }

    public function awayUntil(array $userIds): array
    {
        return [];
    }
}
