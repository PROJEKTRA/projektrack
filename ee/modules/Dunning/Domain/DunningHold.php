<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An invoice the customer is not reminded of for now, for example because it is disputed.
 *
 * @property string $id
 * @property string $invoice_id
 * @property string $reason
 * @property CarbonInterface|null $until last day without a reminder; null until it is taken off
 * @property string $held_by
 */
#[Fillable(['invoice_id', 'reason', 'until', 'held_by'])]
class DunningHold extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'until' => 'date'];
    }
}
