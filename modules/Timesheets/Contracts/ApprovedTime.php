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
     * Of several projects at once (S-1827).
     *
     * @param  list<string>  $projectIds
     * @return list<ApprovedRow> in date order
     */
    public function ofProjects(array $projectIds, string $from, string $to): array;

    /** @return list<ApprovedRow> of one person in all projects (S-1827), in date order */
    public function ofPerson(string $userId, string $from, string $to): array;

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
     * The same for a person in several projects (S-1827).
     *
     * @param  list<string>  $projectIds
     */
    public function openOfPerson(string $userId, array $projectIds, string $from, string $to): int;

    /**
     * Approved billable time of a person, whatever the project: by entry the one it belongs to (itself, or the one it corrects) and its minutes.
     *
     * @return array<string, array{of: string, minutes: int}>
     */
    public function billableOf(string $userId): array;

    /** Whether the user has approved time in the project. */
    public function worked(string $projectId, string $userId): bool;

    /**
     * Approved entries of the project, corrections included, as a query for
     * other modules to join and sum in the database (S-0942, S-0944): columns
     * id, work_package_id, contract_id (the contract when the time was booked,
     * P-4), minutes and billable_minutes, of the current tenant.
     *
     * @param  string|list<string>  $projectIds
     */
    public function approvedQuery(string|array $projectIds, ?string $from = null, ?string $to = null): Builder;
}
