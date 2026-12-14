<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use Modules\Crm\Contracts\ProspectHold;

/** A supplier with incoming invoices is still needed (GS-02). */
final class ProspectPurchases implements ProspectHold
{
    public function held(array $companyIds, string $today): array
    {
        return array_values(array_unique(IncomingInvoice::query()->whereIn('supplier_company_id', $companyIds)->get()->map(fn (IncomingInvoice $i): string => (string) $i->supplier_company_id)->all()));
    }
}
