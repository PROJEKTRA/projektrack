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
 * A customer who asked for an idea, and who of them. Names are looked up when somebody reads who may see customers.
 *
 * @property string $id
 * @property string $idea_id
 * @property string $company_id
 * @property string|null $contact_id
 */
#[Fillable(['idea_id', 'company_id', 'contact_id'])]
class IdeaRequest extends Model
{
    use BelongsToTenant, HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'product_idea_requests';
}
