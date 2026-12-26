<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A quote for a customer; what it offers is in its versions (S-0995).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $number
 * @property string $title
 * @property string $company_id
 * @property string|null $project_id the project made from it
 * @property string|null $invoice_id the invoice drafted from it
 * @property string $currency
 * @property string|null $document_look_id the look chosen for it (S-1853); null = that of the customer
 * @property string $created_by
 */
#[Fillable(['number', 'title', 'company_id', 'project_id', 'invoice_id', 'currency', 'created_by', 'document_look_id'])]
class Quote extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return HasMany<QuoteVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(QuoteVersion::class)->orderBy('version');
    }

    /** The newest version the customer got. */
    public function lastSent(): ?QuoteVersion
    {
        return QuoteVersion::query()->where('quote_id', $this->id)->where('status', '!=', 'draft')->orderByDesc('version')->first();
    }

    public function latest(): QuoteVersion
    {
        return QuoteVersion::query()->where('quote_id', $this->id)->orderByDesc('version')->firstOrFail();
    }
}
