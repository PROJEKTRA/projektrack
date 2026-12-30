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
 * An answer to one contact who asked for an idea, as it was when it was sent (S-2072). It never holds the internal note.
 *
 * @property string $id
 * @property string $idea_id
 * @property string $recipient
 * @property string|null $title as the contact may read it (S-2071)
 * @property string $locale
 * @property string $state
 * @property string|null $answer
 * @property string $status queued, sent or failed
 * @property string $actor_id
 * @property CarbonInterface $created_at
 */
#[Fillable(['idea_id', 'recipient', 'title', 'locale', 'state', 'answer', 'status', 'actor_id'])]
class IdeaMail extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'product_idea_mails';
}
