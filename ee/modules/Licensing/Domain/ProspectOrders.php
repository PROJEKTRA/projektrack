<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use Modules\Crm\Contracts\ProspectHold;

/** A prospect with a licence order is still needed (GS-02). */
final class ProspectOrders implements ProspectHold
{
    public function held(array $companyIds, string $today): array
    {
        return array_values(array_unique(LicenseOrder::query()->whereIn('company_id', $companyIds)->get()->map(fn (LicenseOrder $o): string => (string) $o->company_id)->all()));
    }
}
