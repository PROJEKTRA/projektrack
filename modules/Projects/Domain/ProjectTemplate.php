<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A project template of the company (PRD-TPL-01).
 *
 * @property string $id
 * @property array<array-key, mixed> $payload
 */
#[Fillable(['payload'])]
class ProjectTemplate extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
