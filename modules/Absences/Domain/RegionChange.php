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
 * The day from which other public holidays count, and whose counted before (S-1788). What counts now is
 * in the settings of the company or in the UserRegion of the person.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $user_id null for the company
 * @property CarbonInterface $valid_from
 * @property string|null $region_before null for a person who had those of the company
 * @property string $created_by
 */
#[Fillable(['user_id', 'valid_from', 'region_before', 'created_by'])]
class RegionChange extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_region_changes';

    protected function casts(): array
    {
        return ['valid_from' => 'date'];
    }
}
