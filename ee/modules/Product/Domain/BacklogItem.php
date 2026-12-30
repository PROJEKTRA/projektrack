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
 * The place of a task in the backlog of a product, and how far it is refined (S-1938). A task without a row stands
 * after the others, in the order of its project.
 *
 * @property string $product_id
 * @property string $issue_id
 * @property int|null $position
 * @property string $refinement
 */
#[Fillable(['product_id', 'issue_id', 'position', 'refinement'])]
class BacklogItem extends Model
{
    use BelongsToTenant, HasUlids;

    public const array STATES = ['new', 'discussion', 'ready'];

    protected $table = 'product_backlog_items';
}
