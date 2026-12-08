<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Models\User;
use Modules\ServiceReports\Contracts\ReportInvoices;

/** Reports without an invoicing module. */
final class NoInvoices implements ReportInvoices
{
    public function of(array $reportIds, User $user): array
    {
        return [];
    }

    public function createUrl(User $user): ?string
    {
        return null;
    }
}
