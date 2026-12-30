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
     * @param  string|list<string>  $projectIds  one project or several
     * @return array<string, array{minutes: int, sales_minor: int, without_sales: int, contracts: array<string, array{minutes: int, sales_minor: int, without_sales: int}>}> work package id => sums
     */
    public function byWorkPackage(string|array $projectIds, string $currency): array;

    /**
     * Net sums of the issued invoices of projects in the currency given, per
     * contract (S-1828): cancelled and credited amounts off, a down payment and
     * its final invoice once, without expenses passed on. An invoice belongs to
     * the contract whose number it names, or to the only contract of the project;
     * any other one, or one in another currency, is counted in left_out. One without
     * a project belongs here when it is for the customer and names such a number.
     *
     * @param  array<string, array{contracts: array<string, string>, company: string}>  $projects  by project: every contract of it, id => number, and its customer
     * @param  string|null  $from  first and last day of issue (Y-m-d), both included; null for all
     * @return array<string, array{contracts: array<string, int>, left_out: int}> by project
     */
    public function invoiced(array $projects, string $currency, ?string $from = null, ?string $to = null): array;

    /**
     * Approved billable time that no issued invoice holds, by month of work, work package and the contract it was booked on (S-1920).
     * The value is rounded once for each month, work package, contract and rate, as an invoice does.
     *
     * @param  list<string>  $projectIds
     * @param  non-empty-list<string>|null  $months  one after the other (Y-m); null for all time in one, with the month ''
     * @return list<array{month: string, work_package_id: string, contract_id: string|null, minutes: int, draft_minutes: int, sales_minor: int, without_rate_minutes: int}> "draft_minutes" are the ones on a draft, "without_rate_minutes" those without a value in this currency; both are in "minutes"
     */
    public function notInvoiced(array $projectIds, string $currency, ?array $months): array;

    /**
     * Approved billable minutes from before a day that no issued invoice holds, without their value (S-1920).
     *
     * @param  list<string>  $projectIds
     * @return list<array{work_package_id: string, contract_id: string|null, minutes: int}>
     */
    public function notInvoicedBefore(array $projectIds, string $day): array;

    /** Whether any invoice of the project exists, a draft or a cancelled one included. */
    public function hasInvoices(string $projectId): bool;
}
