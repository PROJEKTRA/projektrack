<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One call: who, for what, with which kinds of data, to which model, at what
 * cost, and what a person decided. The texts themselves are not kept, only
 * their fingerprints.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $rule_id
 * @property string $use_case
 * @property string $provider
 * @property string $model
 * @property list<string> $categories
 * @property 'running'|'done'|'failed' $status
 * @property int $tokens_in
 * @property int $tokens_out
 * @property int $cost_micro millionths of a minor unit
 * @property int|null $duration_ms
 * @property string $input_hash
 * @property string|null $output_hash
 * @property bool|null $accepted
 * @property string|null $decided_by
 * @property CarbonInterface|null $decided_at
 * @property CarbonInterface $created_at
 */
#[Fillable(['user_id', 'rule_id', 'use_case', 'provider', 'model', 'categories', 'status', 'tokens_in', 'tokens_out', 'cost_micro', 'duration_ms', 'input_hash', 'output_hash', 'accepted', 'decided_by', 'decided_at'])]
class AiRequest extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('The log of AI calls is kept.'));
    }

    protected function casts(): array
    {
        return ['categories' => 'array', 'tokens_in' => 'integer', 'tokens_out' => 'integer', 'cost_micro' => 'integer', 'duration_ms' => 'integer', 'accepted' => 'boolean', 'decided_at' => 'datetime'];
    }
}
