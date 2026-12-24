<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A part of a bank transaction that paid an invoice (S-1728). Only the taking back may be written afterwards.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $transaction_id
 * @property string $invoice_id
 * @property string $payment_id
 * @property int $amount_minor
 * @property int|null $invoice_amount_minor
 * @property string|null $invoice_currency
 * @property string|null $rate
 * @property CarbonInterface|null $rate_on
 * @property string $rank
 * @property CarbonInterface $confirmed_on
 * @property string $confirmed_by
 * @property CarbonInterface|null $reversed_at
 * @property string|null $reversed_by
 * @property string|null $reversal_payment_id
 */
#[Fillable(['transaction_id', 'invoice_id', 'payment_id', 'amount_minor', 'invoice_amount_minor', 'invoice_currency', 'rate', 'rate_on', 'rank', 'confirmed_on', 'confirmed_by', 'reversed_at', 'reversed_by', 'reversal_payment_id'])]
class BankMatch extends Model
{
    use BelongsToTenant, HasUlids;

    private const array CHANGEABLE = ['reversed_at', 'reversed_by', 'reversal_payment_id', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $match): void {
            if (array_diff(array_keys($match->getDirty()), self::CHANGEABLE) !== [] || $match->getOriginal('reversed_at') !== null) {
                throw new LogicException('A match is only taken back, never changed.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('A match is never deleted.');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'invoice_amount_minor' => 'integer', 'rate_on' => 'date', 'confirmed_on' => 'date', 'reversed_at' => 'datetime'];
    }
}
