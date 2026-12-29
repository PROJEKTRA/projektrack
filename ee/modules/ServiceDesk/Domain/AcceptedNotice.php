<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Notifications\AppNotice;

/** Tells who invited a contact to the portal that somebody accepted (S-1893). */
class AcceptedNotice extends AppNotice
{
    public function __construct(private readonly string $name, private readonly string $companyId, private readonly string $company) {}

    public function type(): string
    {
        return 'servicedesk.accepted';
    }

    public function message(): string
    {
        return 'servicedesk:notice.accepted';
    }

    public function arguments(): array
    {
        return ['name' => $this->name, 'company' => $this->company];
    }

    public function url(): string
    {
        return "/crm/companies/{$this->companyId}";
    }

    public function subject(): array
    {
        return ['companies', $this->companyId];
    }
}
