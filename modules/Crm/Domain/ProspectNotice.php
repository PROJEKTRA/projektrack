<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Notifications\AppNotice;

/** The data of a prospect is erased soon; who may keep it is told. */
class ProspectNotice extends AppNotice
{
    public function __construct(
        private readonly string $companyId,
        private readonly string $number,
        private readonly string $date,
    ) {}

    public function type(): string
    {
        return 'crm.prospect_ends';
    }

    public function message(): string
    {
        return 'crm:prospect.notice';
    }

    /** @return array<string, scalar> */
    public function arguments(): array
    {
        return ['number' => $this->number, 'date' => $this->date];
    }

    public function url(): string
    {
        return "/crm/companies/{$this->companyId}";
    }
}
