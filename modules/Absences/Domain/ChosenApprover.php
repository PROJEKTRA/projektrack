<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Who decides on the absences of one person (PRD-ABS-03).
 *
 * @property string $id
 * @property string $user_id
 * @property string $approver_id
 */
#[Fillable(['user_id', 'approver_id'])]
class ChosenApprover extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_approvers';
}
