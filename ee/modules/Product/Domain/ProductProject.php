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
 * A project that works for a product.
 *
 * @property string $id
 * @property string $product_id
 * @property string $project_id
 */
#[Fillable(['product_id', 'project_id'])]
class ProductProject extends Model
{
    use BelongsToTenant, HasUlids;
}
