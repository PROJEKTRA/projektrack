<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A queue of the company beside the ready ones (S-1897). Everybody reads its name; what it holds is asked for each person.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property array<string, string> $filter as RequestFilter reads it
 * @property string $sort
 * @property string|null $head_id who is told by rules when something is wrong in it (S-1911)
 * @property bool $handed_only holds only what was handed to it
 */
#[Fillable(['name', 'filter', 'sort', 'head_id', 'handed_only'])]
class ServiceQueue extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return HasMany<QueuePerson, $this> among whom a rule gives its requests out (S-1910) */
    public function people(): HasMany
    {
        return $this->hasMany(QueuePerson::class)->orderBy('position');
    }

    protected function casts(): array
    {
        return ['filter' => 'array', 'handed_only' => 'boolean'];
    }
}
