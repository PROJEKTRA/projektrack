<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What a product is to reach (S-2061).
 *
 * @phpstan-import-type Kept from Progress
 *
 * @property string $id
 * @property string $product_id
 * @property string|null $parent_id
 * @property string $title
 * @property string|null $reason
 * @property string|null $responsible_id
 * @property CarbonInterface|null $starts_on
 * @property CarbonInterface|null $ends_on
 * @property string $state
 * @property string|null $outcome
 * @property Kept|null $result of the day it was closed
 */
#[Fillable(['product_id', 'parent_id', 'title', 'reason', 'responsible_id', 'starts_on', 'ends_on', 'state', 'outcome', 'result'])]
class Goal extends Model
{
    use BelongsToTenant, HasUlids;

    public const array STATES = ['open', 'reached', 'not_reached', 'dropped'];

    protected $table = 'product_goals';

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'result' => 'array'];
    }
}
