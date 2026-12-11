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
 * How a project shows its tasks in columns.
 *
 * @phpstan-type Column array{name: string, statuses: list<string>, limit: int|null}
 *
 * @property string $id
 * @property string $project_id
 * @property string $kind kanban or scrum
 * @property list<Column>|null $columns statuses as "workflow.status"
 */
#[Fillable(['project_id', 'kind', 'columns'])]
class Board extends Model
{
    use BelongsToTenant, HasUlids;

    public const array KINDS = ['kanban', 'scrum'];

    protected function casts(): array
    {
        return ['columns' => 'array'];
    }
}
