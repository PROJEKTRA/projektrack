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
 * A wish for a product, before it is work (S-1941).
 *
 * @property string $id
 * @property string $product_id
 * @property string $title
 * @property string|null $description
 * @property string $state
 * @property string $author_id
 * @property string|null $answer everybody who asked reads it
 * @property string|null $internal_note stays with those who decide
 * @property string|null $issue_id the task or epic it became
 * @property string|null $initiative_id the initiative it became
 * @property CarbonInterface $created_at
 */
#[Fillable(['product_id', 'title', 'description', 'state', 'author_id', 'answer', 'internal_note', 'issue_id', 'initiative_id'])]
class Idea extends Model
{
    use BelongsToTenant, HasUlids;

    public const array STATES = ['new', 'considered', 'planned', 'done', 'declined'];

    protected $table = 'product_ideas';
}
