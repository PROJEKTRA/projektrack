<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Models\StoredFile;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A file of one version of a quote (S-1835). Only those of a draft change.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $quote_version_id
 * @property string $file_id
 * @property int $position
 * @property-read StoredFile $file
 */
#[Fillable(['quote_version_id', 'file_id', 'position'])]
class QuoteFile extends Model
{
    use BelongsToTenant, HasUlids;

    protected $casts = ['position' => 'integer'];

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    protected static function booted(): void
    {
        $guard = function (QuoteFile $file): void {
            if (! QuoteVersion::query()->findOrFail($file->quote_version_id)->isDraft()) {
                throw new LogicException('The files of a sent quote do not change; a new version does.');
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }
}
