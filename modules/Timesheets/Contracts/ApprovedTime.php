<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * Approved time, corrections included, for service reports and invoices.
 *
 * @phpstan-type ApprovedRow array{id: string, date: string, user_id: string, user: string, work_package_id: string, project_id: string, minutes: int, billable_minutes: int, description: string|null, correction: bool, corrects: string|null}
 */
interface ApprovedTime
{
    /** @return list<ApprovedRow> in date order */
    public function between(string $projectId, string $from, string $to): array;

    /**
     * All projects at once, only what sums need.
     *
     * @return array<string, list<array{id: string, minutes: int, billable_minutes: int}>> by project
     */
    public function sums(string $from, string $to): array;

    /**
     * Approved entries of all projects in date order, at most $limit, read with one query.
     *
     * @return list<array{id: string, date: string, user: string, project_id: string, minutes: int}>
     */
    public function first(string $from, string $to, int $limit): array;

    /** How many entries in the period are not approved yet. */
    public function openCount(string $projectId, string $from, string $to): int;

    /**
     * Approved minutes of the project on the work packages up to and including $to, corrections included, summed by the database.
     *
     * @param  list<string>  $workPackageIds
     */
    public function minutesOn(string $projectId, array $workPackageIds, string $to): int;

    /** Whether the user has approved time in the project. */
    public function worked(string $projectId, string $userId): bool;
}
