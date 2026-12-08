<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Contracts;

use App\Models\User;

/**
 * The invoices of report versions, for the list of reports (S-0961). Given
 * by the invoicing module; without it there are none.
 */
interface ReportInvoices
{
    /**
     * @param  list<string>  $reportIds
     * @return array<string, array{url: string, standing: bool}> report id => address of its standing invoice, or of the newest one when all were cancelled, for what the user may see
     */
    public function of(array $reportIds, User $user): array;

    /** Where "Create invoice" is sent, or null when the user may not create invoices. */
    public function createUrl(User $user): ?string;
}
