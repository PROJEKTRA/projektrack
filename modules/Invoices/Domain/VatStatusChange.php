<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Another VAT status of the company from a day on (S-1787).
 *
 * @property string $id
 * @property string $tenant_id
 * @property CarbonImmutable $valid_from
 * @property string $status_before the status until the day before
 * @property string|null $created_by
 */
#[Fillable(['valid_from', 'status_before', 'created_by'])]
class VatStatusChange extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['valid_from' => 'immutable_date'];
    }
}
