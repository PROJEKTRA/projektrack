<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Notifications\AppNotice;

/** Tells who set a rate by hand that minutes were added and the usual rate counts again (S-1781); without the amount. */
class EntryRateEnded extends AppNotice
{
    public function __construct(private readonly string $person, private readonly string $date) {}

    public function type(): string
    {
        return 'rates.entry_rate_ended';
    }

    public function message(): string
    {
        return 'rates:notice.entry_rate_ended';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['person' => $this->person, 'date' => $this->date];
    }

    public function url(): string
    {
        return '/timesheets/approvals';
    }
}
