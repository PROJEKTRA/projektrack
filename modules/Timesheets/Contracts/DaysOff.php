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
     * @return array<string, array{label: string, away: bool}> by date; "away" days take no booking
     */
    public function between(string $userId, string $from, string $to): array;
}
