<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Models\StoredFile;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An own DOCX template of service reports (S-1850), for a customer, a language, both or all.
 *
 * @property string $id
 * @property string|null $company_id
 * @property string|null $locale
 * @property string $place
 * @property string $file_id
 * @property string $created_by
 * @property CarbonInterface|null $created_at
 * @property StoredFile $file
 */
#[Fillable(['company_id', 'locale', 'place', 'file_id', 'created_by'])]
class ReportTemplate extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }
}
