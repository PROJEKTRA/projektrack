<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One imported statement (S-1727): its identity in the file, the hash of the file and the balances it states.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $account_id
 * @property string $statement_id
 * @property string $file_sha256
 * @property string $format
 * @property CarbonInterface $from_on
 * @property CarbonInterface $to_on
 * @property int|null $opening_minor
 * @property int|null $closing_minor
 * @property string|null $file_id
 * @property string|null $imported_by
 */
#[Fillable(['account_id', 'statement_id', 'file_sha256', 'format', 'from_on', 'to_on', 'opening_minor', 'closing_minor', 'file_id', 'imported_by'])]
class BankStatement extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        // What the bank stated is kept as it was stated.
        static::updating(function (): never {
            throw new LogicException('An imported statement is never changed.');
        });
        static::deleting(function (): never {
            throw new LogicException('An imported statement is never deleted.');
        });
    }

    protected function casts(): array
    {
        return ['from_on' => 'date', 'to_on' => 'date', 'opening_minor' => 'integer', 'closing_minor' => 'integer'];
    }
}
