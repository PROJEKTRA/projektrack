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
 * A file that belongs to an idea.
 *
 * @property string $id
 * @property string $idea_id
 * @property string $file_id
 */
#[Fillable(['idea_id', 'file_id'])]
class IdeaFile extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $table = 'product_idea_files';
}
