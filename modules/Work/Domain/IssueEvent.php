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
use LogicException;

/**
 * One change of a field.
 *
 * @property string $id
 * @property string $issue_id
 * @property string|null $actor_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string|null $rule name of the rule that made the change
 * @property CarbonInterface $occurred_at
 */
#[Fillable(['issue_id', 'actor_id', 'field', 'old_value', 'new_value', 'rule', 'occurred_at'])]
class IssueEvent extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The history of a task does not change.'));
    }

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
