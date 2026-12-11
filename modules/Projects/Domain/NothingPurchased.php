<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use Modules\Projects\Contracts\PurchasedCosts;

final class NothingPurchased implements PurchasedCosts
{
    /** @return array{} */
    public function byWorkPackage(string $projectId, string $currency): array
    {
        return [];
    }

    public function exist(string $projectId): bool
    {
        return false;
    }
}
