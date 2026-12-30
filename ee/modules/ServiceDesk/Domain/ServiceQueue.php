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

/**
 * A queue of the company beside the ready ones (S-1897). Everybody reads its name; what it holds is asked for each person.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property array<string, string> $filter as RequestFilter reads it
 * @property string $sort
 */
#[Fillable(['name', 'filter', 'sort'])]
class ServiceQueue extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['filter' => 'array'];
    }
}
