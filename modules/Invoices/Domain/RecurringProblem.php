<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Notifications\AppNotice;

/**
 * Tells who set up a recurring invoice that it cannot make a draft.
 */
class RecurringProblem extends AppNotice
{
    public function __construct(private readonly string $title) {}

    public function type(): string
    {
        return 'invoices.recurring';
    }

    public function message(): string
    {
        return 'invoices:recurring.notice_problem';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['title' => $this->title];
    }

    public function url(): string
    {
        return '/invoices/recurring';
    }
}
