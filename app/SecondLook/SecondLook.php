<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SecondLook;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One question for the yes of a second person, and its answer (S-1890, S-1891).
 *
 * @property string $id
 * @property string $record_type table of the document
 * @property string $record_id
 * @property string $action
 * @property int|null $version of a quote
 * @property string $mark
 * @property int $amount_minor
 * @property string $currency
 * @property array<string, mixed>|null $details what a cancellation or a credit note would say
 * @property 'open'|'approved'|'refused'|'replaced' $status
 * @property string|null $asked_by
 * @property string|null $decided_by
 * @property string|null $reason
 * @property CarbonInterface|null $decided_at
 * @property CarbonInterface|null $used_at
 * @property CarbonInterface $created_at
 */
#[Fillable(['record_type', 'record_id', 'action', 'version', 'mark', 'amount_minor', 'currency', 'details', 'status', 'asked_by', 'decided_by', 'reason', 'decided_at', 'used_at'])]
class SecondLook extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['version' => 'integer', 'amount_minor' => 'integer', 'details' => 'encrypted:array', 'reason' => 'encrypted', 'decided_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
