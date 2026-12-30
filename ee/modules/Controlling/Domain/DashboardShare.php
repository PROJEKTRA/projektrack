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
 * Who may look at a dashboard besides its owner (S-1922): a person, a department, or with neither everybody of the company.
 *
 * @property string|null $user_id
 * @property string|null $department_id
 */
#[Fillable(['dashboard_id', 'user_id', 'department_id'])]
class DashboardShare extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'controlling_dashboard_shares';
}
