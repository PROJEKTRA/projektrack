<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Cards somebody put together (S-2048). What they show is asked anew for whoever looks.
 *
 * @phpstan-import-type Card from Cards
 *
 * @property string $id
 * @property string $owner_id
 * @property string $name
 * @property list<Card> $cards
 */
#[Fillable(['owner_id', 'name', 'cards'])]
class OwnDashboard extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'controlling_dashboards';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cards' => 'array'];
    }
}
