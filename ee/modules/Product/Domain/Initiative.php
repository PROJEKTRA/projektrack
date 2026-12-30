<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A large plan with one name: epics and tasks of several teams (S-2063).
 *
 * @property string $id
 * @property string $product_id
 * @property string|null $goal_id
 * @property string $title
 * @property string|null $description
 * @property string|null $responsible_id
 * @property string $state
 * @property CarbonInterface|null $starts_on
 * @property CarbonInterface|null $ends_on
 * @property string $horizon now, next or later, set by hand
 * @property bool $outside may be shown to people outside the company (S-1937)
 * @property int $position order inside the column, over all products
 * @property CarbonInterface|null $deleted_at
 * @property-read Collection<int, InitiativeItem> $items
 */
#[Fillable(['product_id', 'goal_id', 'title', 'description', 'responsible_id', 'state', 'starts_on', 'ends_on', 'horizon', 'position'])]
class Initiative extends Model
{
    use BelongsToTenant, HasUlids, SoftDeletes;

    public const array STATES = ['planned', 'in_progress', 'done', 'dropped'];

    public const array HORIZONS = ['now', 'next', 'later'];

    protected $table = 'product_initiatives';

    /** @return HasMany<InitiativeItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InitiativeItem::class)->orderBy('id');
    }

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'outside' => 'boolean'];
    }
}
