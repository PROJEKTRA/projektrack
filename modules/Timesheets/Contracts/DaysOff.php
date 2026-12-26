<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Contracts;

/**
 * Days on which a person is off. The absences module rebinds this.
 */
interface DaysOff
{
    /**
     * @return array<string, array{label: string, away: bool, works: bool}> by date; "away" days take no booking; "works": the person works all the same, for example at home or half the day
     */
    public function between(string $userId, string $from, string $to): array;

    /** @return list<string> the days the person is expected to work, without holidays and whole days of absence */
    public function workingDays(string $userId, string $from, string $to): array;
}
