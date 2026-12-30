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
 * One change of a release, an initiative or an idea.
 *
 * @property string $id
 * @property string $product_id
 * @property string $kind release, initiative or idea
 * @property string $about_id
 * @property string|null $actor_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property CarbonInterface $occurred_at
 */
#[Fillable(['product_id', 'kind', 'about_id', 'actor_id', 'field', 'old_value', 'new_value', 'occurred_at'])]
class ProductEvent extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
