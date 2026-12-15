<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use Modules\Projects\Contracts\PackageReferences;

/**
 * Rate and surcharge rules that are set for one work package (BL-102).
 */
final class PackageRules implements PackageReferences
{
    public function reason(array $packageIds): ?string
    {
        $rates = RateRule::query()->where('scope', 'work_package')->whereIn('scope_id', $packageIds)->exists();

        return $rates || SurchargeRule::query()->where('scope', 'work_package')->whereIn('scope_id', $packageIds)->exists() ? 'rates' : null;
    }
}
