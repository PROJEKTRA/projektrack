<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/** Time that was handed in and is not approved yet, for whoever wants to know what it may bring (S-1920). */
interface SubmittedTime
{
    /**
     * The entries with minutes for the customer, as they would be billed today. For sums only: whose time it is may
     * not be shown.
     *
     * @param  list<string>  $projectIds
     * @param  string  $from  first and last day of work (Y-m-d), both included
     * @return list<array{id: string, user_id: string, project_id: string, work_package_id: string, contract_id: string|null, job_role_id: string|null, date: string, billable_minutes: int}>
     */
    public function billable(array $projectIds, string $from, string $to): array;
}
