<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A receipt of a bank transaction (S-1732). Like the statement it belongs to, it is kept: never changed
 * and never removed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $transaction_id
 * @property string $file_id
 * @property string $added_by
 */
#[Fillable(['transaction_id', 'file_id', 'added_by'])]
class BankReceipt extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A receipt does not change.'));
        static::deleting(fn () => throw new LogicException('A receipt is kept for the books.'));
    }
}
