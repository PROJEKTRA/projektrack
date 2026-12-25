<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether and with which model a company uses AI for one thing, and which
 * data may go there.
 *
 * @property string $id
 * @property string $use_case
 * @property bool $enabled
 * @property string|null $provider_id
 * @property list<string> $categories
 * @property int|null $day_requests
 * @property int|null $month_cost minor units of the base currency
 */
#[Fillable(['use_case', 'enabled', 'provider_id', 'categories', 'day_requests', 'month_cost'])]
class UseCaseSetting extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'ai_use_cases';

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'categories' => 'array', 'day_requests' => 'integer', 'month_cost' => 'integer'];
    }
}
