<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Contracts;

/** Contacts of a customer were changed or removed (S-2000). Told inside the transaction; which ones is asked of ContactDirectory. */
final readonly class ContactsChanged
{
    public function __construct(public string $companyId) {}
}
