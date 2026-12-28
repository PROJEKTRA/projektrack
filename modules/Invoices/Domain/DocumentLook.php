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
 * A look of documents with a name (S-1853): a layout and the choices another document type may have too.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property array<array-key, mixed> $options
 */
#[Fillable(['name', 'options'])]
class DocumentLook extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['options' => 'array'];
    }
}
