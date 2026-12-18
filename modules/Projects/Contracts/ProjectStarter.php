<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * Starts a project with its contract and work packages in one go, for example
 * from an accepted quote (S-0997). The caller checks the permissions.
 */
interface ProjectStarter
{
    /**
     * @param  array{name: string, company_id: string, currency: string, billing_model: string, contract_number: string, start_date: string, budget_minutes: int|null, budget_minor: int|null, fields?: mixed}  $project  fields: the own fields of the company by field id (BL-104); the required ones are asked, and a required one the actor may not see refuses the start
     * @param  list<array{name: string, planned_minutes: int|null, planned_cost_minor: int|null, billable: bool}>  $packages
     * @return array{id: string, number: string, packages: list<string>} the ids of the packages in the order given
     */
    public function start(array $project, array $packages, User $actor): array;

    /**
     * The own fields of the company the actor may see and so is asked for (BL-104).
     *
     * @return list<array{id: string, name: string, type: string, options: list<string>, required: bool, restricted: bool, in_list: bool}>
     */
    public function fields(User $actor): array;
}
