<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What one link to a roadmap shows (S-1937).
 *
 * @property string $id
 * @property string|null $product_id null for every active product
 * @property string $locale
 * @property 'none'|'quarter'|'day' $dates
 * @property bool $products
 * @property bool $goals
 * @property bool $states
 * @property string $actor_id
 */
#[Fillable(['product_id', 'locale', 'dates', 'products', 'goals', 'states', 'actor_id'])]
class RoadmapShare extends Model
{
    use BelongsToTenant, HasUlids;

    public const array DATES = ['none', 'quarter', 'day'];

    protected $table = 'product_roadmap_shares';

    protected function casts(): array
    {
        return ['products' => 'boolean', 'goals' => 'boolean', 'states' => 'boolean'];
    }
}
