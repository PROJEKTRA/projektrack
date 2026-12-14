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
 * One line of the checklist of a task.
 *
 * @property string $id
 * @property string $issue_id
 * @property string $text
 * @property bool $done
 * @property int $sort_order
 */
#[Fillable(['issue_id', 'text', 'done', 'sort_order'])]
class IssueCheck extends Model
{
    use BelongsToTenant, HasUlids;

    /** More than this is a list of tasks, not of points on one. */
    public const int MOST = 100;

    protected function casts(): array
    {
        return ['done' => 'boolean', 'sort_order' => 'integer'];
    }
}
