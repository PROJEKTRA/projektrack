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
 * @phpstan-import-type Kept from Progress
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
 * @property CarbonInterface|null $closed_at when somebody said that it is out
 * @property Kept|null $result how it stood then
 * @property array<string, Kept>|null $days its work day by day until then
 * @property array<string, int>|null $shares person => percent of the time; who is missing has all of it for the release
 * @property CarbonInterface $created_at
 * @property array{to: string|null, ids: list<string>}|null $moved what was open and where it went
 */
#[Fillable(['product_id', 'name', 'version', 'description', 'state', 'starts_on', 'planned_on', 'released_on', 'closed_at', 'result', 'moved', 'days', 'shares'])]
class Release extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'product_releases';

    /** States in which tasks can still be put in. */
    public const array OPEN = ['planned', 'in_progress'];

    /** What a list of releases reads: all but the days, which can be long. */
    public const array LISTED = ['id', 'product_id', 'name', 'version', 'description', 'state', 'starts_on', 'planned_on', 'released_on', 'closed_at', 'result', 'created_at'];

    public const array STATES = ['planned', 'in_progress', 'released', 'dropped'];

    /** Name and version, once where the name has the version in it. */
    public function label(): string
    {
        // As a word of its own: "Release 11.4" does not say version 1.4.
        return $this->version === null || preg_match('/(?<![\p{L}\p{N}])(?<![\p{L}\p{N}][.])'.preg_quote($this->version, '/').'(?![.]?[\p{L}\p{N}])/u', $this->name) === 1 ? $this->name : "{$this->name} {$this->version}";
    }

    public function open(): bool
    {
        return in_array($this->state, self::OPEN, true);
    }

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'planned_on' => 'date', 'released_on' => 'date', 'closed_at' => 'datetime', 'result' => 'array', 'moved' => 'array', 'days' => 'array', 'shares' => 'array'];
    }
}
