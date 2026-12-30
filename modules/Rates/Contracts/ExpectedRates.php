<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Contracts;

/** What an hour that has no value yet would be charged at, by the rules of today (S-1920, S-2032). Nothing is stored. */
interface ExpectedRates
{
    /**
     * @param  list<array{id: string|null, user_id: string|null, project_id: string, work_package_id: string, contract_id: string|null, job_role_id: string|null, date: string}>  $rows  "id" of an entry, whose own rate comes first; without a person only rules for everybody count
     * @return list<string|null> in the same order: the rate with its surcharges in the currency of the project, null when there is none
     */
    public function expected(array $rows): array;
}
