<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Notifications\AppNotice;

/**
 * Tells a person that an expense came back, with the reason.
 */
class ExpenseReturned extends AppNotice
{
    public function __construct(private readonly string $reason, private readonly string $date, private readonly int $count = 1) {}

    public function type(): string
    {
        return 'expenses.returned';
    }

    public function message(): string
    {
        return 'expenses:notice.returned';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['date' => $this->date, 'reason' => $this->reason, 'count' => $this->count];
    }

    public function url(): string
    {
        return '/expenses?month='.substr($this->date, 0, 7);
    }
}
