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
use LogicException;

/**
 * A sealed month of the cash book (S-1733): its report as it was, with a hash. Never changed or deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $period
 * @property string $currency
 * @property int $opening_minor
 * @property int $closing_minor
 * @property int $entry_count
 * @property string $content
 * @property string $content_hash
 * @property string $sealed_by
 */
#[Fillable(['period', 'currency', 'opening_minor', 'closing_minor', 'entry_count', 'content', 'content_hash', 'sealed_by'])]
class CashMonth extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A sealed month does not change.'));
        static::deleting(fn () => throw new LogicException('A sealed month is never deleted.'));
    }

    protected function casts(): array
    {
        return ['opening_minor' => 'integer', 'closing_minor' => 'integer', 'entry_count' => 'integer'];
    }
}
