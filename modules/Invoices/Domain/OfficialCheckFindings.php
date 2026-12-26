<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Doctor\Finding;
use App\Doctor\FindingSource;

/** Whether the validator for e-invoices answers, for the doctor (S-1838); nothing where none is set. */
final readonly class OfficialCheckFindings implements FindingSource
{
    public function __construct(private OfficialCheck $official) {}

    public function findings(): array
    {
        return $this->official->on() ? [new Finding('einvoice_check', Finding::WARNING, $this->official->answers())] : [];
    }
}
