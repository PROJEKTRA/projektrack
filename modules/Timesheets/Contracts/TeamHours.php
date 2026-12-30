<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

use App\Models\User;

/**
 * How much time people have in a period (PRD-ABS-07), without public
 * holidays and approved absences. The absence module answers.
 */
interface TeamHours
{
    /**
     * @param  list<string>  $userIds
     * @param  array<string, list<array{0: string, 1: string}>>|null  $within  person => first and last days that count, such as those in a project; null for all
     * @param  User|null  $for  who sees the sum: a last day still to come counts only when this person may know it
     * @return array{full: int, free: int}|null minutes with and without absences; null when nobody knows
     */
    public function between(array $userIds, string $from, string $to, ?array $within = null, ?User $for = null): ?array;

    /**
     * The same for each person and day (S-2034): the one place that knows the hours to work for load and
     * utilization. Nobody has any before their first and after their last day in the company.
     *
     * @param  list<string>  $userIds
     * @return array<string, array<string, array{full: int, free: int, assumed: bool}>>|null person => date => minutes; days without hours to work are missing, "assumed" is a day of eight hours because no working time is set
     */
    public function days(array $userIds, string $from, string $to): ?array;

    /**
     * What people usually work in a period: their working times without public holidays. It knows nothing of absences,
     * so it is also there without that module.
     *
     * @param  list<string>  $userIds
     * @return array<string, int> person => minutes
     */
    public function usual(array $userIds, string $from, string $to): array;
}
