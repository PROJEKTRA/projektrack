<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Notifications\AppNotice;

/**
 * News about an absence. Never names the type, as e-mail leaves the product.
 */
class AbsenceNotice extends AppNotice
{
    /** @param 'requested'|'approved'|'rejected'|'cancelled'|'taken_back'|'deputy' $what */
    public function __construct(
        private readonly string $what,
        private readonly string $name,
        private readonly string $from,
        private readonly string $to,
        private readonly string $reason = '',
    ) {}

    public function type(): string
    {
        return $this->what === 'requested' ? 'absences.requested' : 'absences.decided';
    }

    public function message(): string
    {
        return 'absences:notice.'.$this->what.($this->reason === '' ? '' : '_reason');
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['name' => $this->name, 'from' => $this->from, 'to' => $this->to, ...($this->reason === '' ? [] : ['reason' => $this->reason])];
    }

    public function url(): string
    {
        return match ($this->what) {
            'requested' => '/absences/approvals',
            'deputy', 'taken_back' => '/absences/team?month='.substr($this->from, 0, 7),
            default => '/absences',
        };
    }
}
