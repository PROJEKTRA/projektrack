<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Notifications\AppNotice;

/** Reports a rule made wait for the person who approves them (PRD-REP-08). */
class ReportsReady extends AppNotice
{
    public function __construct(private readonly int $count, private readonly string $from, private readonly string $to) {}

    public function type(): string
    {
        return 'service_reports.ready';
    }

    public function message(): string
    {
        return 'service_reports:notice.ready';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['count' => $this->count, 'from' => $this->from, 'to' => $this->to];
    }

    public function url(): string
    {
        return '/service-reports';
    }
}
