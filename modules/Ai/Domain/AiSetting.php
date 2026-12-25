<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per company.
 *
 * @property string $id
 * @property bool $enabled
 * @property string|null $accepted_by
 * @property CarbonInterface|null $accepted_at
 * @property bool $redact
 * @property int|null $month_cost minor units of the base currency
 * @property int|null $user_month_cost the same for one person, without what rules asked
 * @property int|null $day_requests
 * @property int|null $user_day_requests
 */
#[Fillable(['enabled', 'accepted_by', 'accepted_at', 'redact', 'month_cost', 'user_month_cost', 'day_requests', 'user_day_requests'])]
class AiSetting extends Model
{
    use BelongsToTenant, HasUlids;

    public static function current(): self
    {
        return self::query()->first() ?? new self(['enabled' => false, 'redact' => true, 'month_cost' => 2000, 'day_requests' => 300, 'user_day_requests' => 50]);
    }

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'accepted_at' => 'datetime', 'redact' => 'boolean', 'month_cost' => 'integer', 'user_month_cost' => 'integer', 'day_requests' => 'integer', 'user_day_requests' => 'integer'];
    }
}
