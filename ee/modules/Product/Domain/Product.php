<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What several teams build together (S-1932).
 *
 * @property string $id
 * @property string $name
 * @property string $key short, in capital letters, once in a company
 * @property string|null $description
 * @property string|null $responsible_id
 * @property string $state active or closed
 * @property string $color
 * @property string $measure what its sums count (S-1939)
 * @property list<string>|null $ready_needs what a task needs before it is ready (S-1938)
 * @property bool $portal_open whether customers send ideas for it in the portal (S-2071)
 * @property bool $portal_votes whether they see how many voted
 * @property-read Collection<int, ProductProject> $projects
 */
#[Fillable(['name', 'key', 'description', 'responsible_id', 'state', 'color', 'measure', 'ready_needs', 'portal_open', 'portal_votes'])]
class Product extends Model
{
    use BelongsToTenant, HasUlids;

    /** Colors of the charts, which are right in light and dark. */
    public const array COLORS = ['blue', 'orange', 'navy', 'teal', 'gray', 'indigo'];

    protected function casts(): array
    {
        return ['ready_needs' => 'array', 'portal_open' => 'boolean', 'portal_votes' => 'boolean'];
    }

    /** @return HasMany<ProductProject, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(ProductProject::class)->orderBy('id');
    }
}
