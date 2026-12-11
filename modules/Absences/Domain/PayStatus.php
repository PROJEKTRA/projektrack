<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether the law gives a person overtime, from a day on until the next entry.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property CarbonInterface $valid_from
 * @property string $status nonexempt, exempt or contractor
 * @property string|null $rule one of OvertimeLaw::RULES, only for nonexempt
 */
#[Fillable(['user_id', 'valid_from', 'status', 'rule'])]
class PayStatus extends Model
{
    use BelongsToTenant, HasUlids;

    public const array STATUSES = ['nonexempt', 'exempt', 'contractor'];

    protected $table = 'absence_pay_statuses';

    protected function casts(): array
    {
        return ['valid_from' => 'date'];
    }
}
