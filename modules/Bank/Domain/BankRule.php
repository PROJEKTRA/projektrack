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

/**
 * The account of a payer that a person had remembered as one customer (S-1728).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $iban_hash the keyed hash of the account, as of the accounts of the company
 * @property string $company_id
 * @property string $match_id
 * @property string $created_by
 */
#[Fillable(['iban_hash', 'company_id', 'match_id', 'created_by'])]
class BankRule extends Model
{
    use BelongsToTenant, HasUlids;
}
