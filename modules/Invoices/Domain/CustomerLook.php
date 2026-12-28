<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The look the documents of a customer have (S-1853).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $document_look_id
 */
#[Fillable(['company_id', 'document_look_id'])]
class CustomerLook extends Model
{
    use BelongsToTenant, HasUlids;
}
