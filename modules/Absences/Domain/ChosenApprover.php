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
 * @property string|null $approver_id null when the leads of the projects decide
 * @property bool $by_lead
 */
#[Fillable(['user_id', 'approver_id', 'by_lead'])]
class ChosenApprover extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_approvers';

    protected function casts(): array
    {
        return ['by_lead' => 'boolean'];
    }
}
