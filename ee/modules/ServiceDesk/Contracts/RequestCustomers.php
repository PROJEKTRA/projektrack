<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Contracts;

/** For other modules: which customer asked for the work of a task (S-2000). */
interface RequestCustomers
{
    /** @return array{company_id: string, contact_id: string|null, private: bool, address: string|null}|null null for a task without a request; "address" is that of the account that asked, while it is open, and says who alone may hear of a private one */
    public function of(string $taskId): ?array;

    /** Whether the company ended the access of this contact: like mails about requests, no question reaches them then. */
    public function ended(string $companyId, string $contactId, string $address): bool;
}
