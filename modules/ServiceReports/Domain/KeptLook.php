<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The look with which the reports of a customer start (S-1840).
 *
 * @property string $company_id
 * @property array<array-key, mixed> $look
 */
#[Fillable(['company_id', 'look'])]
class KeptLook extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'report_looks';

    protected function casts(): array
    {
        return ['look' => 'array'];
    }
}
