<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A contract of a project with its rounding rule (S-0941).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string $number
 * @property string $contract_type
 * @property string $status
 * @property CarbonInterface|null $start_date
 * @property CarbonInterface|null $end_date
 * @property int|null $budget_minutes
 * @property int|null $budget_minor in the currency of the project
 * @property list<int>|null $budget_warnings in percent; null for the usual ones, empty for none
 * @property int|null $rounding_minutes null: as the client (S-1836)
 * @property int|null $minimum_minutes null: as the client
 */
#[Fillable(['project_id', 'number', 'contract_type', 'status', 'start_date', 'end_date', 'budget_minutes', 'budget_minor', 'budget_warnings', 'rounding_minutes', 'minimum_minutes'])]
class Contract extends Model
{
    use BelongsToTenant, HasUlids;

    public const array TYPES = ['framework', 'call_off', 'time_and_material', 'fixed_price', 'hour_package', 'retainer', 'maintenance'];

    /** @return list<int> when the budgets warn, in percent */
    public function warnings(): array
    {
        return $this->budget_warnings ?? Budgets::THRESHOLDS;
    }

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'budget_minutes' => 'integer', 'budget_minor' => 'integer', 'budget_warnings' => 'array', 'rounding_minutes' => 'integer', 'minimum_minutes' => 'integer'];
    }
}
