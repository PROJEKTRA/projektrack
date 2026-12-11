<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $issue_id
 * @property string $user_id
 * @property bool $watching
 */
#[Fillable(['issue_id', 'user_id', 'watching'])]
class IssueWatcher extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['watching' => 'boolean'];
    }
}
