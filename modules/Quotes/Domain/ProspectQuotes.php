<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Support\Lists;
use Modules\Crm\Contracts\ProspectHold;

/** A prospect with an accepted or a still open quote is not erased (GS-02). */
final class ProspectQuotes implements ProspectHold
{
    public function held(array $companyIds, string $today): array
    {
        return Lists::strings(Quote::query()->whereIn('company_id', $companyIds)
            ->whereHas('versions', fn ($q) => $q->where('status', 'accepted')
                ->orWhere(fn ($open) => $open->whereIn('status', ['draft', 'sent'])->whereDate('valid_until', '>=', $today)))
            ->distinct()->pluck('company_id'));
    }
}
