<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

/**
 * Who is away today, shown where somebody is chosen (PRD-ABS-08). Only until
 * when, never why.
 */
interface Availability
{
    /**
     * @param  list<string>  $userIds
     * @return array<string, string> user id => last day away (Y-m-d); who is here is missing
     */
    public function awayUntil(array $userIds): array;
}
