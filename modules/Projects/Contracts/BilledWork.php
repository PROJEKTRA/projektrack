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
     * work package, summed by the database. Drafts invoice nothing yet.
     *
     * @return array<string, array{minutes: int, sales_minor: int}> work package id => sums
     */
    public function byWorkPackage(string $projectId, string $currency): array;
}
