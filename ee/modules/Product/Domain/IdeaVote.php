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
 * One voice of a person for an idea.
 *
 * @property string $id
 * @property string $idea_id
 * @property string $user_id
 * @property string|null $company_id the customer of somebody who voted in the portal (S-2071)
 * @property string|null $contact_id
 */
#[Fillable(['idea_id', 'user_id', 'company_id', 'contact_id'])]
class IdeaVote extends Model
{
    use BelongsToTenant, HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'product_idea_votes';
}
