<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Modules\Bank\Contracts\SupplierInvoices;

/** No module keeps invoices of suppliers. */
final class NoSupplierInvoices implements SupplierInvoices
{
    public function allowed(User $by): bool
    {
        return false;
    }

    public function unpaid(User $by, string $currency): array
    {
        return [];
    }

    public function due(User $by, array $ids): array
    {
        return [];
    }

    public function pay(string $id, string $currency, int $minor, string $on, User $by): string
    {
        throw new AuthorizationException;
    }

    public function takeBack(string $paymentId, User $by): void
    {
        throw new AuthorizationException;
    }
}
