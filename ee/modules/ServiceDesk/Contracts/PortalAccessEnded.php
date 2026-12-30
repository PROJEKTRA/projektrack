<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Contracts;

/** The access of a contact of this customer to the portal ended, for whatever reason (S-2000). */
final readonly class PortalAccessEnded
{
    public function __construct(public string $companyId) {}
}
