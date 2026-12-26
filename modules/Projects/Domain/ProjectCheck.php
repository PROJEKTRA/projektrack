<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One point of the list of a project's start (S-1805).
 *
 * @property string $id
 * @property string $project_id
 * @property string $text
 * @property int $sort_order
 * @property CarbonInterface|null $done_at
 * @property string|null $done_by
 */
#[Fillable(['project_id', 'text', 'sort_order', 'done_at', 'done_by'])]
class ProjectCheck extends Model
{
    use BelongsToTenant, HasUlids;

    /** @var array<string, string> */
    protected $casts = ['done_at' => 'datetime', 'sort_order' => 'integer'];
}
