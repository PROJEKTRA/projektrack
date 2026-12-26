<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Notifications\AppNotice;

/** The hours of a job role in a contract reached a threshold (S-1841). */
class RoleHoursReached extends AppNotice
{
    public function __construct(
        private readonly string $contract,
        private readonly string $role,
        private readonly int $threshold,
        private readonly string $projectId,
        private readonly string $period,
        private readonly ?string $from,
        private readonly ?string $to,
    ) {}

    public function type(): string
    {
        return 'projects.budget';
    }

    public function message(): string
    {
        return 'projects:notice.role_hours';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['contract' => $this->contract, 'role' => $this->role, 'percent' => $this->threshold, 'period' => $this->period, 'from' => $this->from ?? '', 'to' => $this->to ?? ''];
    }

    public function url(): string
    {
        return '/projects/'.$this->projectId;
    }
}
