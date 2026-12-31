<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use Modules\Projects\Contracts\RebilledExpenses;

/** Without the module of expenses the customer pays none. */
final class NothingRebilled implements RebilledExpenses
{
    public function approved(string $projectId, string $currency): array
    {
        return ['count' => 0, 'minor' => 0, 'other' => 0];
    }

    public function approvedOf(array $projectIds, string $currency): array
    {
        return [];
    }

    public function own(array $projectIds, string $currency, ?string $countedFrom, ?string $from = null, ?string $to = null): array
    {
        return [];
    }
}
