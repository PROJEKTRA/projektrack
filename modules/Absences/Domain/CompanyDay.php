<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A day on which the whole company is closed, for example a day the government declares off.
 *
 * @property string $id
 * @property string $tenant_id
 * @property CarbonInterface $day
 * @property string $name
 */
#[Fillable(['day', 'name'])]
class CompanyDay extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_company_days';

    protected function casts(): array
    {
        return ['day' => 'date'];
    }
}
