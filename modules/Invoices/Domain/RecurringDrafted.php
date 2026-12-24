<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Notifications\AppNotice;

/**
 * Tells who set up a recurring invoice that drafts wait to be checked.
 */
class RecurringDrafted extends AppNotice
{
    public function __construct(private readonly int $count) {}

    public function type(): string
    {
        return 'invoices.recurring';
    }

    public function message(): string
    {
        return 'invoices:recurring.notice';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['count' => $this->count];
    }

    public function url(): string
    {
        return '/invoices?status=draft';
    }
}
