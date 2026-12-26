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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * What a person spent for a project. Approved, it does not change; an approver
 * can give it back while no invoice holds it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $project_id
 * @property string $type
 * @property CarbonInterface $spent_on
 * @property string $description
 * @property string|null $quantity
 * @property string|null $rate_id
 * @property string|null $unit_rate
 * @property int $amount_minor as paid, with tax
 * @property int $tax_minor
 * @property string $currency
 * @property bool $rebillable
 * @property string|null $receipt_id
 * @property string $status draft, submitted, approved or rejected
 * @property CarbonInterface|null $submitted_at
 * @property string|null $decided_by
 * @property string|null $decided_for whose deputy decided (S-1844)
 * @property CarbonInterface|null $decided_at
 * @property string|null $reject_reason
 * @property CarbonInterface|null $approved_at the first approval; from then on it is never deleted
 */
#[Fillable(['user_id', 'project_id', 'type', 'spent_on', 'description', 'quantity', 'rate_id', 'unit_rate', 'amount_minor', 'tax_minor', 'currency', 'rebillable', 'receipt_id', 'status', 'submitted_at', 'decided_by', 'decided_for', 'decided_at', 'reject_reason', 'approved_at'])]
class Expense extends Model
{
    use BelongsToTenant, HasUlids;

    /** Counted at an agreed rate. */
    public const array RATED = ['mileage', 'per_diem'];

    public const array TYPES = ['mileage', 'per_diem', 'hotel', 'transport', 'meals', 'other'];

    public const array EDITABLE = ['draft', 'rejected'];

    protected static function booted(): void
    {
        static::updating(function (Expense $expense): void {
            $back = $expense->status === 'rejected' && array_diff(array_keys($expense->getDirty()), ['status', 'reject_reason', 'decided_by', 'decided_for', 'decided_at', 'updated_at']) === [];
            if ($expense->getOriginal('status') === 'approved' && ! $back) {
                throw new LogicException('An approved expense does not change.');
            }
        });
        static::deleting(function (Expense $expense): void {
            if (! in_array($expense->getOriginal('status'), self::EDITABLE, true) || $expense->getOriginal('approved_at') !== null) {
                throw new LogicException('Only a draft is deleted.');
            }
        });
    }

    /** @return HasOne<ExpensePayment, $this> the mark that it was paid back to the person, next to the expense and not on it */
    public function payment(): HasOne
    {
        return $this->hasOne(ExpensePayment::class);
    }

    /** @return HasMany<UndoneExpensePayment, $this> payments that were taken back, the latest first (S-1832) */
    public function undonePayments(): HasMany
    {
        return $this->hasMany(UndoneExpensePayment::class)->orderByDesc('undone_at')->orderByDesc('id');
    }

    protected function casts(): array
    {
        return ['spent_on' => 'date', 'quantity' => 'decimal:2', 'unit_rate' => 'decimal:4', 'amount_minor' => 'integer', 'tax_minor' => 'integer', 'rebillable' => 'boolean', 'submitted_at' => 'datetime', 'decided_at' => 'datetime', 'approved_at' => 'datetime'];
    }
}
