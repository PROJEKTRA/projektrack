<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Support\Lists;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What somebody works as, for example Technical Architect; not a permission role.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property ?CarbonInterface $retired_at
 */
#[Fillable(['name'])]
class JobRole extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['retired_at' => 'datetime'];
    }

    /**
     * Takes these roles for writing until the transaction ends, so none is deleted while a new record names it (S-1746).
     *
     * @param  list<string>  $ids
     * @return list<string> those that exist
     */
    public static function hold(array $ids): array
    {
        return Lists::strings(self::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id'));
    }
}
