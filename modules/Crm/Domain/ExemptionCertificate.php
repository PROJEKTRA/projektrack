<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A sales tax exemption certificate of a customer (PRD-US-02).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string|null $state two letters; null for every state
 * @property string $number
 * @property string $reason
 * @property CarbonInterface $valid_from
 * @property CarbonInterface|null $valid_to
 * @property string|null $file_id
 */
#[Fillable(['company_id', 'state', 'number', 'reason', 'valid_from', 'valid_to', 'file_id'])]
class ExemptionCertificate extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'tax_exemption_certificates';

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_to' => 'date'];
    }
}
