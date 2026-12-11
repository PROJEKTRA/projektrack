<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name a string key for shipped ones, else the words of the tenant
 * @property string|null $template
 * @property string|null $standard
 * @property string|null $current_version_id
 */
#[Fillable(['name', 'template', 'standard', 'current_version_id'])]
class WorkflowDefinition extends Model
{
    use BelongsToTenant, HasUlids;
}
