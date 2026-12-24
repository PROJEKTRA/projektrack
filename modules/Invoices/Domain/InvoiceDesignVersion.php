<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The look of the invoice as it was before a change (S-1704): the layout and the
 * options, never the own fields or the uploaded files. For quotes and service
 * reports the options say whether they looked like invoices ("same").
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $document the document type whose look changed
 * @property array<array-key, mixed> $options
 * @property string $created_by who replaced this look
 * @property CarbonImmutable $created_at when it was replaced
 */
#[Fillable(['document', 'options', 'created_by'])]
class InvoiceDesignVersion extends Model
{
    use BelongsToTenant, HasUlids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['options' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
