<?php

// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

namespace Modules\Invoices\Domain;

use App\Models\User;
use Modules\Invoices\Contracts\BillableQuotes;

/** Without the quotes module no invoice is made from a quote. */
final class NoQuotes implements BillableQuotes
{
    public function offered(User $user): bool
    {
        return false;
    }

    public function waiting(User $user): array
    {
        return [];
    }
}
