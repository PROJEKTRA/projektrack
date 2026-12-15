<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use Modules\Projects\Contracts\PackageReferences;

/**
 * Service reports made for one work package (BL-102).
 */
final class PackageReports implements PackageReferences
{
    public function reason(array $packageIds): ?string
    {
        return ServiceReport::query()->where('scope', 'work_package')->whereIn('scope_id', $packageIds)->exists() ? 'reports' : null;
    }
}
