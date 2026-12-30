<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The minutes of an allocation on one day.
 *
 * @property string $id
 * @property string $allocation_id
 * @property CarbonInterface $day
 * @property int $minutes
 */
#[Fillable(['allocation_id', 'day', 'minutes'])]
class AllocationDay extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $table = 'planning_days';

    protected function casts(): array
    {
        return ['day' => 'date', 'minutes' => 'integer'];
    }
}
