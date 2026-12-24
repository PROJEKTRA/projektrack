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
 * The invoice of a supplier that an outgoing bank transaction paid (S-1749). Only the taking back may be written afterwards.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $transaction_id
 * @property string $invoice_id
 * @property string $payment_id
 * @property int $amount_minor
 * @property CarbonInterface $confirmed_on
 * @property string $confirmed_by
 * @property CarbonInterface|null $reversed_at
 * @property string|null $reversed_by
 */
#[Fillable(['transaction_id', 'invoice_id', 'payment_id', 'amount_minor', 'confirmed_on', 'confirmed_by', 'reversed_at', 'reversed_by'])]
class BankSupplierPayout extends Model
{
    use BelongsToTenant, HasUlids;

    private const array CHANGEABLE = ['reversed_at', 'reversed_by', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $payout): void {
            if (array_diff(array_keys($payout->getDirty()), self::CHANGEABLE) !== [] || $payout->getOriginal('reversed_at') !== null) {
                throw new LogicException('A paid supplier invoice is only taken back, never changed.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('A paid supplier invoice is never deleted.');
        });
    }

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'confirmed_on' => 'date', 'reversed_at' => 'datetime'];
    }
}
