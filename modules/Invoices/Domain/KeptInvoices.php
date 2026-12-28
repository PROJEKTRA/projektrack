<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Update\Kept;
use App\Update\Tally;
use Illuminate\Support\Facades\DB;

/** Numbers and content of all issued invoices, cancellations and credit notes (S-1878). */
final class KeptInvoices implements Kept
{
    public function kept(): array
    {
        $issued = fn (string ...$columns): string => Tally::of(DB::table('invoices')->where('status', '!=', 'draft')->orderBy('tenant_id')->orderBy('id')->select(['tenant_id', ...$columns])->cursor());

        return [
            'invoices:kept.numbers' => $issued('kind', 'number'),
            'invoices:kept.documents' => $issued('number', 'content_hash', 'net_minor', 'tax_minor', 'gross_minor', 'issue_date'),
        ];
    }
}
