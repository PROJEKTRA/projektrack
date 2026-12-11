<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Authorization\ProjectScoped;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-type Sum array{points: float, count: int}
 * @phpstan-type Day array{day: string, points: float, count: int}
 *
 * @property string $id
 * @property string $project_id
 * @property string $name
 * @property string|null $goal
 * @property string $state planned, active or closed
 * @property CarbonInterface|null $start_date
 * @property CarbonInterface|null $end_date
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $completed_at
 * @property Sum|null $plan
 * @property array{done: Sum, left: Sum, days: list<Day>}|null $result
 */
#[Fillable(['project_id', 'name', 'goal', 'state', 'start_date', 'end_date', 'started_at', 'completed_at', 'plan', 'result'])]
class Sprint extends Model implements ProjectScoped
{
    use BelongsToTenant, HasUlids;

    public function scopedProjectId(): string
    {
        return $this->project_id;
    }

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'plan' => 'array', 'result' => 'array'];
    }
}
