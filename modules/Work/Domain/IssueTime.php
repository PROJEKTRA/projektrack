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
 * Booked time that went into a task.
 *
 * @property string $id
 * @property string $issue_id
 * @property string $user_id
 * @property CarbonInterface $work_date
 * @property int $minutes
 * @property string|null $note
 * @property string $time_entry_id
 */
#[Fillable(['issue_id', 'user_id', 'work_date', 'minutes', 'note', 'time_entry_id'])]
class IssueTime extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['work_date' => 'date', 'minutes' => 'integer'];
    }
}
