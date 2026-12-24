<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Contracts;

use App\Models\User;

/**
 * The invoices of suppliers an outgoing payment of the bank may pay (S-1749). A module that keeps such invoices
 * implements it; without one the bank proposes none. Amounts are integer minor units.
 */
interface SupplierInvoices
{
    /** Whether the user may see these invoices and mark them paid. */
    public function allowed(User $by): bool;

    /** @return list<array{id: string, number: string, supplier: string}> not paid yet, in this currency */
    public function unpaid(User $by, string $currency): array;

    /**
     * What is left to pay of these invoices; nothing where another copy of the same bill is paid.
     *
     * @param  list<string>  $ids
     * @return array<string, int> by invoice id
     */
    public function due(User $by, array $ids): array;

    /**
     * Marks an invoice as paid: refused unless it is still open, in this currency and for exactly this amount.
     *
     * @return string the id of the payment
     */
    public function pay(string $id, string $currency, int $minor, string $on, User $by): string;

    /** Opens the invoice of this payment again; the payment stays as a record. */
    public function takeBack(string $paymentId, User $by): void;
}
