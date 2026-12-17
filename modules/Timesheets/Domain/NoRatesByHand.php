<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use Modules\Timesheets\Contracts\RatesSetByHand;

final class NoRatesByHand implements RatesSetByHand
{
    public function among(array $entryIds): array
    {
        return [];
    }
}
