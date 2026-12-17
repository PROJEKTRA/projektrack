<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Modules\TenantModules;
use Modules\Timesheets\Contracts\RatesSetByHand;

final class EntryRatesByHand implements RatesSetByHand
{
    public function __construct(private readonly TenantModules $modules) {}

    public function among(array $entryIds): array
    {
        if (! $this->modules->isEnabled('rates')) {
            return [];
        }

        return array_values(EntryRate::query()->whereIn('time_entry_id', $entryIds)->get()->map(fn (EntryRate $r): string => $r->time_entry_id)->all());
    }
}
