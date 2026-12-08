<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A file of an issued document as it was first rendered (S-0972).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $invoice_id
 * @property string $kind pdf or xml
 * @property string $disk
 * @property string $path
 * @property string $sha256
 * @property int $size_bytes
 * @property CarbonInterface $retain_until
 */
#[Fillable(['invoice_id', 'kind', 'disk', 'path', 'sha256', 'size_bytes', 'retain_until'])]
class InvoiceOriginal extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Archived originals do not change.');
        });
        // After the end only through the documented, logged process (ADR-0008), never automatically.
        static::deleting(function (InvoiceOriginal $original): void {
            if (now(app(TenantContext::class)->current()->timezone)->toDateString() <= $original->retain_until->toDateString()) {
                throw new LogicException('Archived originals are kept until the end of their retention.');
            }
        });
    }

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'retain_until' => 'date'];
    }
}
