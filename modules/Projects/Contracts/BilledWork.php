<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * Approved time on issued invoices, answered by the invoicing module
 * (S-0945). Without it nothing is invoiced.
 */
interface BilledWork
{
    /** Whether the user may see what was invoiced. */
    public function seenBy(User $user, string $projectId): bool;

    /**
     * Billable minutes and their frozen sales value in the currency given, of
     * approved entries held by an issued invoice that is not cancelled, per
     * work package, summed by the database. Drafts invoice nothing yet. The
     * value is rounded once per invoice, work package and rate, as the lines
     * of an invoice from time are; entries with billable minutes but without a
     * value in that currency are counted in without_sales, never guessed.
     * Under contracts the same for the time booked on each contract (P-4),
     * the value of each invoice line split over the contracts, so the parts
     * add up to the line (FIN-11 of 0.11).
     *
     * @return array<string, array{minutes: int, sales_minor: int, without_sales: int, contracts: array<string, array{minutes: int, sales_minor: int, without_sales: int}>}> work package id => sums
     */
    public function byWorkPackage(string $projectId, string $currency): array;

    /** Whether any invoice of the project exists, a draft or a cancelled one included. */
    public function hasInvoices(string $projectId): bool;
}
