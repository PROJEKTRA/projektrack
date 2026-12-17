<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

use Illuminate\Database\Query\Builder;

/**
 * Approved time, corrections included, for service reports and invoices.
 *
 * @phpstan-type ApprovedRow array{id: string, date: string, user_id: string, user: string, work_package_id: string, contract_id: string|null, job_role_id: string|null, project_id: string, minutes: int, billable_minutes: int, description: string|null, correction: bool, corrects: string|null}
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
     * Approved minutes of the project booked on the contract up to and including $to, corrections included,
     * summed by the database. Time counts at the contract its work package had when it was booked (P-4).
     */
    public function contractMinutes(string $projectId, string $contractId, string $to): int;

    /** Whether the user has approved time in the project. */
    public function worked(string $projectId, string $userId): bool;

    /**
     * Approved entries of the project, corrections included, as a query for
     * other modules to join and sum in the database (S-0942, S-0944): columns
     * id, work_package_id, contract_id (the contract when the time was booked,
     * P-4), minutes and billable_minutes, of the current tenant.
     */
    public function approvedQuery(string $projectId): Builder;
}
