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
 * Somebody has a dashboard beside the start page, or in its place.
 *
 * @property string $user_id
 * @property string $dashboard_id
 * @property bool $first
 */
#[Fillable(['user_id', 'dashboard_id', 'first'])]
class DashboardUse extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'controlling_dashboard_uses';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['first' => 'boolean'];
    }
}
