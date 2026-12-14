<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Support\Lists;
use Modules\Crm\Contracts\ProspectHold;

/** A prospect with an invoice or a recurring invoice is not erased (GS-02). */
final class ProspectInvoices implements ProspectHold
{
    public function held(array $companyIds, string $today): array
    {
        return array_values(array_unique([
            ...Lists::strings(Invoice::query()->whereIn('company_id', $companyIds)->distinct()->pluck('company_id')),
            ...Lists::strings(RecurringInvoice::query()->whereIn('company_id', $companyIds)->distinct()->pluck('company_id')),
        ]));
    }
}
