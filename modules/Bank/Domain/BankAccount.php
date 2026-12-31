<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Support\Iban;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use LogicException;

/**
 * A bank account of the company (S-1727). The IBAN is stored encrypted; the keyed hash finds it again.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $currency
 * @property string|null $iban_enc
 * @property string|null $iban_hash
 * @property string|null $domestic_number
 * @property bool $active
 * @property array<string, mixed>|null $csv_mapping the columns of the CSV file of the bank, chosen once
 */
#[Fillable(['name', 'currency', 'iban_enc', 'iban_hash', 'domestic_number', 'active', 'csv_mapping'])]
class BankAccount extends Model
{
    use BelongsToTenant, HasUlids;

    /** The only columns that may change: what the account is called and whether it is in use. */
    private const array CHANGEABLE = ['name', 'active', 'csv_mapping', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $account): void {
            if (array_diff(array_keys($account->getDirty()), self::CHANGEABLE) !== []) {
                throw new LogicException('The currency and the number of a bank account are not changed: add another account.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('A bank account is never deleted, only set inactive.');
        });
    }

    protected function casts(): array
    {
        return ['active' => 'boolean', 'csv_mapping' => 'array'];
    }

    public function iban(): ?string
    {
        return $this->iban_enc !== null ? Crypt::decryptString($this->iban_enc) : null;
    }

    /** The keyed hash of an IBAN, to look it up without keeping it readable. */
    public static function hash(string $iban, #[\SensitiveParameter] ?string $key = null): string
    {
        return hash_hmac('sha256', Iban::plain($iban), $key ?? config()->string('app.key'));
    }
}
