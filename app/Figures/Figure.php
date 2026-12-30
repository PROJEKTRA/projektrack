<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Figures;

/**
 * A figure of the program as reports, dashboards, limits and the API know it (S-2044): its key, its unit, what it
 * can be asked by and the rights it needs. Its name and its formula are texts of its module, "figure.<key>" and
 * "figure.<key>_formula".
 */
final readonly class Figure
{
    /**
     * @param  'minutes'|'amount'|'percent'|'number'  $unit  amounts in minor units with their currency, a percent whole
     * @param  list<'project'|'customer'|'person'|'month'>  $by
     * @param  list<string>  $permissions  all of them are needed; where a right belongs to a project, only for its projects
     * @param  list<string>  $scopes  a token needs beside that of the list
     * @param  list<string>  $personScopes  the same when it is asked by person
     * @param  bool  $period  false when it says how things stand today, whatever the period
     */
    public function __construct(
        public string $key,
        public string $unit,
        public array $by,
        public array $permissions = [],
        public array $scopes = [],
        public array $personScopes = [],
        public bool $period = true,
    ) {}
}
