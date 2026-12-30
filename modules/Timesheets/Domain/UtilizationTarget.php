<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The utilization a department, or the company, wants to reach (S-2036).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $scope the department, or "company"
 * @property int $percent
 */
#[Fillable(['scope', 'percent'])]
class UtilizationTarget extends Model
{
    use BelongsToTenant, HasUlids;

    public const string COMPANY = 'company';

    protected function casts(): array
    {
        return ['percent' => 'integer'];
    }
}
