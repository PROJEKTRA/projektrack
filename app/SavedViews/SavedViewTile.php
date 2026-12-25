<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SavedViews;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Somebody has a saved view on the dashboard.
 *
 * @property string $view_id
 * @property string $user_id
 */
#[Fillable(['view_id', 'user_id'])]
class SavedViewTile extends Model
{
    use BelongsToTenant, HasUlids;
}
