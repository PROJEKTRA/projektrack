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
 */
#[Fillable(['name', 'currency', 'iban_enc', 'iban_hash', 'domestic_number', 'active'])]
class BankAccount extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function iban(): ?string
    {
        return $this->iban_enc !== null ? Crypt::decryptString($this->iban_enc) : null;
    }

    /** The keyed hash of an IBAN, to look it up without keeping it readable. */
    public static function hash(string $iban): string
    {
        return hash_hmac('sha256', Iban::plain($iban), config()->string('app.key'));
    }
}
