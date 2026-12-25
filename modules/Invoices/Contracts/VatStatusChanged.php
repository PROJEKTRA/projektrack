<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

use App\Models\User;

/** From a day on the company has this VAT status: what was calculated with the old one is calculated again (S-1787). */
final readonly class VatStatusChanged
{
    public function __construct(public string $from, public string $status, public User $actor) {}
}
