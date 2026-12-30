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
 * The order of a project before it took over the one of the product, to undo it on the same day (S-1938).
 *
 * @property string $product_id
 * @property string $project_id
 * @property string|null $actor_id
 * @property list<string> $before
 * @property CarbonInterface $created_at
 */
#[Fillable(['product_id', 'project_id', 'actor_id', 'before'])]
class OrderTake extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'product_order_takes';

    protected function casts(): array
    {
        return ['before' => 'array'];
    }
}
