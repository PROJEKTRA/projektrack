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
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property string $issue_id
 * @property string $author_id
 * @property string $body
 * @property CarbonInterface|null $edited_at
 * @property string|null $rule name of the rule that wrote it
 * @property CarbonInterface $created_at
 */
#[Fillable(['issue_id', 'author_id', 'body', 'edited_at', 'rule'])]
class IssueComment extends Model
{
    use BelongsToTenant, HasUlids, SoftDeletes;

    protected function casts(): array
    {
        return ['edited_at' => 'datetime'];
    }
}
