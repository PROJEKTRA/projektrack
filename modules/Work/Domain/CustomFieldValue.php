<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $custom_field_id
 * @property string $issue_id
 * @property string|null $value_string
 * @property string|null $value_number
 * @property CarbonInterface|null $value_date
 */
#[Fillable(['custom_field_id', 'issue_id', 'value_string', 'value_number', 'value_date'])]
class CustomFieldValue extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['value_number' => 'decimal:4', 'value_date' => 'date'];
    }

    /** "3.5" and not "3.5000". */
    public function raw(): string
    {
        return match (true) {
            $this->value_number !== null => (string) preg_replace('/\.?0+\z/', '', $this->value_number),
            $this->value_date !== null => $this->value_date->toDateString(),
            default => (string) $this->value_string,
        };
    }
}
