<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The sales rate of one time entry, set before its approval (BL-038). It
 * wins over every rule when the entry is valued.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $time_entry_id
 * @property string $rate
 * @property string $currency
 * @property string $reason
 * @property string $set_by
 */
#[Fillable(['time_entry_id', 'rate', 'currency', 'reason', 'set_by'])]
class EntryRate extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['rate' => 'decimal:4'];
    }
}
