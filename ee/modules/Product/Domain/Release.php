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
 * What goes out together on a day (S-1933).
 *
 * @property string $id
 * @property string $product_id
 * @property string $name
 * @property string|null $version
 * @property string|null $description
 * @property string $state
 * @property CarbonInterface|null $starts_on
 * @property CarbonInterface|null $planned_on
 * @property CarbonInterface|null $released_on
 */
#[Fillable(['product_id', 'name', 'version', 'description', 'state', 'starts_on', 'planned_on', 'released_on'])]
class Release extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'product_releases';

    /** States in which tasks can still be put in. */
    public const array OPEN = ['planned', 'in_progress'];

    public const array STATES = ['planned', 'in_progress', 'released', 'dropped'];

    /** Name and version, once where the name has the version in it. */
    public function label(): string
    {
        return $this->version === null || str_contains($this->name, $this->version) ? $this->name : "{$this->name} {$this->version}";
    }

    public function open(): bool
    {
        return in_array($this->state, self::OPEN, true);
    }

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'planned_on' => 'date', 'released_on' => 'date'];
    }
}
