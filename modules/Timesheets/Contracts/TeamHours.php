<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * How much time people have in a period (PRD-ABS-07), without public
 * holidays and approved absences. The absence module answers.
 */
interface TeamHours
{
    /**
     * @param  list<string>  $userIds
     * @return array{full: int, free: int}|null minutes with and without absences; null when nobody knows
     */
    public function between(array $userIds, string $from, string $to): ?array;
}
