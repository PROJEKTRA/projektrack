<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

/**
 * Approved working time of a project, answered by the time tracking module
 * (S-0942, S-0944).
 */
interface ApprovedMinutes
{
    /**
     * Approved minutes and billable minutes per work package, corrections
     * included, summed by the database; under contracts the part booked on
     * each contract (P-4).
     *
     * @param  string|list<string>  $projectIds  one project or several
     * @param  string|null  $from  first and last day of work (Y-m-d), both included; null for all
     * @return array<string, array{minutes: int, billable_minutes: int, contracts: array<string, array{minutes: int, billable_minutes: int}>}> work package id => sums
     */
    public function byWorkPackage(string|array $projectIds, ?string $from = null, ?string $to = null): array;

    /**
     * Approved minutes of job roles on contracts, before rounding; $from and $to (Y-m-d), both included, or null for all days.
     * Time without a role counts for the first role the person ever had in the project; '' for people without one.
     *
     * @param  list<string>  $contractIds
     * @return array<string, array<string, int>> contract id => job role id => minutes
     */
    public function byRole(array $contractIds, ?string $from, ?string $to): array;

    /**
     * Minutes booked on contracts on the days from $from to $to (Y-m-d), both included, that are not approved yet:
     * drafts, submitted and returned ones, before rounding.
     *
     * @param  list<string>  $contractIds
     * @return array<string, int> contract id => minutes
     */
    public function openByContract(array $contractIds, string $from, string $to): array;

    /**
     * Approved minutes of one project on the days from $from to $to (Y-m-d), both included: the sum of
     * byWorkPackage() restricted by the work date. A correction carries the day of the entry it corrects.
     */
    public function approvedInPeriod(string $projectId, string $from, string $to): int;

    /** Entries of one project on the days from $from to $to (Y-m-d), both included, that are not approved yet: drafts, submitted and returned ones. */
    public function openInPeriod(string $projectId, string $from, string $to): int;
}
