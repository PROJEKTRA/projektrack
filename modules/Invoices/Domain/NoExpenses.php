<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Modules\Invoices\Contracts\BillableExpenses;

final class NoExpenses implements BillableExpenses
{
    public function open(array $projectIds, string $locale): array
    {
        return [];
    }

    public function lock(array $ids, array $projectIds, string $locale): array
    {
        return [];
    }
}
