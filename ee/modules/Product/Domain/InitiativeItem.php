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
 * An epic or a single task in an initiative.
 *
 * @property string $id
 * @property string $initiative_id
 * @property string $issue_id
 * @property string $project_id
 */
#[Fillable(['initiative_id', 'issue_id', 'project_id'])]
class InitiativeItem extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'product_initiative_items';
}
