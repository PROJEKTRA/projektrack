<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Modules\Projects\Contracts\CustomerHold;

/** Requests of one customer, and the time on them, never go to another one with their project (S-1994). */
final class RequestsOfProject implements CustomerHold
{
    public function against(string $projectId, string $companyId): ?string
    {
        return ServiceRequest::query()->where('project_id', $projectId)->where('company_id', '!=', $companyId)->exists() ? (string) __('servicedesk:errors.project_customer') : null;
    }
}
