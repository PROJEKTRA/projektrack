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
use Illuminate\Support\Facades\Crypt;
use LogicException;

/**
 * What the bank reported (S-1727). Never changed and never deleted afterwards: only the status
 * (open, matched, ignored) and the reason for ignoring it may change.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $statement_id
 * @property string $account_id
 * @property CarbonInterface $booked_on
 * @property CarbonInterface|null $value_on
 * @property int $amount_minor
 * @property string $currency
 * @property bool $reversal
 * @property string|null $counterparty_name
 * @property string|null $counterparty_iban_enc
 * @property string|null $reference
 * @property string|null $bank_ref
 * @property string $dedupe_key
 * @property string $status
 * @property string|null $ignore_reason
 */
#[Fillable(['statement_id', 'account_id', 'booked_on', 'value_on', 'amount_minor', 'currency', 'reversal', 'counterparty_name', 'counterparty_iban_enc', 'reference', 'bank_ref', 'dedupe_key', 'status', 'ignore_reason'])]
class BankTransaction extends Model
{
    use BelongsToTenant, HasUlids;

    /** The only columns that may change after the import. */
    private const array CHANGEABLE = ['status', 'ignore_reason', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $transaction): void {
            if (array_diff(array_keys($transaction->getDirty()), self::CHANGEABLE) !== []) {
                throw new LogicException('A bank transaction is kept as the bank reported it.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('A bank transaction is never deleted.');
        });
    }

    protected function casts(): array
    {
        return ['booked_on' => 'date', 'value_on' => 'date', 'amount_minor' => 'integer', 'reversal' => 'boolean'];
    }

    public function counterpartyIban(): ?string
    {
        return $this->counterparty_iban_enc !== null ? Crypt::decryptString($this->counterparty_iban_enc) : null;
    }
}
