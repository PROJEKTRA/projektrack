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
use Illuminate\Support\Facades\Crypt;

/**
 * The account of a person for paying back expenses (S-1730).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $holder
 * @property string $iban_enc
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['user_id', 'holder', 'iban_enc'])]
class PayeeAccount extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'expense_payee_accounts';

    public function iban(): string
    {
        return Crypt::decryptString($this->iban_enc);
    }
}
