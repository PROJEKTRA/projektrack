<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Support\Lists;
use Modules\Crm\Contracts\ProspectHold;

/** A prospect with a project is not erased (GS-02). */
final class ProspectProjects implements ProspectHold
{
    public function held(array $companyIds, string $today): array
    {
        return Lists::strings(Project::query()->whereIn('company_id', $companyIds)->distinct()->pluck('company_id'));
    }
}
