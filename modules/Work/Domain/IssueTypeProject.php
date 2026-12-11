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
 * What a project does otherwise with a type of task.
 *
 * @property string $id
 * @property string $issue_type_id
 * @property string $project_id
 * @property string|null $workflow_id
 * @property bool $enabled
 */
#[Fillable(['issue_type_id', 'project_id', 'workflow_id', 'enabled'])]
class IssueTypeProject extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
