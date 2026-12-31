<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Contracts;

use App\Models\User;

/**
 * For a module with pages of its own in the portal (S-2071): who stands there and for which customers. Its routes carry
 * "module:servicedesk", "portal.staff" and "access:portal" like those of the portal itself.
 */
interface PortalCustomers
{
    /** Whether the company has the portal switched on. */
    public function isOpen(): bool;

    /** The account whose portal this request shows; 404 when there is none. */
    public function visitor(): User;

    /** @return array<string, array{name: string, contact_id: string}> by customer: the open ties of the visitor; none for anybody else */
    public function customers(): array;

    /** Whether the company ended the access of this contact or closed the account with this address: then nothing is written to them any more. */
    public function ended(string $companyId, string $contactId, string $address): bool;
}
