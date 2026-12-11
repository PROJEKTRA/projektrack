<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Somebody has a filter on the dashboard.
 *
 * @property string $filter_id
 * @property string $user_id
 */
#[Fillable(['filter_id', 'user_id'])]
class WorkFilterTile extends Model
{
    use BelongsToTenant, HasUlids;
}
