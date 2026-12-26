<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A payment of an expense that was taken back, with who, when and why (S-1832). It counts nowhere and never changes.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $expense_id
 * @property CarbonInterface $paid_back_on
 * @property string $paid_by
 * @property string|null $reference
 * @property CarbonInterface|null $paid_at
 * @property string $undone_by
 * @property CarbonInterface $undone_at
 * @property string $reason
 */
#[Fillable(['id', 'expense_id', 'paid_back_on', 'paid_by', 'reference', 'paid_at', 'undone_by', 'undone_at', 'reason'])]
class UndoneExpensePayment extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Undone payments do not change.'));
        static::deleting(fn () => throw new LogicException('Undone payments are not deleted.'));
    }

    protected function casts(): array
    {
        return ['paid_back_on' => 'date', 'paid_at' => 'datetime', 'undone_at' => 'datetime'];
    }
}
