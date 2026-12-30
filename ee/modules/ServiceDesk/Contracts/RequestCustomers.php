<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Contracts;

/** For other modules: which customer asked for the work of a task (S-2000). */
interface RequestCustomers
{
    /** @return array{company_id: string, contact_id: string|null}|null null for a task without a request */
    public function of(string $taskId): ?array;
}
