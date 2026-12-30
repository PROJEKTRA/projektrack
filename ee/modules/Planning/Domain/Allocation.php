<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Models\User;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Projects\Domain\WorkPackage;

/**
 * Hours of a person on a work package in a period (S-1926). It is a plan: it books nothing and costs nothing.
 *
 * @property string $id
 * @property string $project_id
 * @property string $work_package_id
 * @property string|null $user_id null: nobody has the hours any more
 * @property CarbonInterface $start_date
 * @property CarbonInterface $end_date
 * @property int $minutes in all
 * @property int|null $minutes_per_week as entered, when the hours were given for each week
 * @property bool $tentative
 * @property bool $told whether the person heard of it
 * @property string|null $planned_by
 * @property CarbonInterface|null $left_on last day of somebody whose account was deleted
 * @property int $lock_version
 * @property-read User|null $user
 * @property-read WorkPackage $package
 * @property-read Collection<int, AllocationDay> $days
 */
#[Fillable(['project_id', 'work_package_id', 'user_id', 'start_date', 'end_date', 'minutes', 'minutes_per_week', 'tentative', 'told', 'planned_by', 'left_on', 'lock_version'])]
class Allocation extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'planning_allocations';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<WorkPackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(WorkPackage::class, 'work_package_id');
    }

    /** @return HasMany<AllocationDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(AllocationDay::class)->orderBy('day');
    }

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'minutes' => 'integer', 'minutes_per_week' => 'integer', 'tentative' => 'boolean', 'told' => 'boolean', 'left_on' => 'date', 'lock_version' => 'integer'];
    }
}
