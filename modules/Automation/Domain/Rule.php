<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $project_id null for the whole company
 * @property string $owner_id
 * @property string|null $runs_as_id a service account it runs as; null for its owner (S-2006)
 * @property bool $enabled
 * @property string|null $paused why it was stopped by itself
 * @property string $trigger
 * @property string|null $current_version_id
 * @property CarbonInterface|null $next_run_at
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['name', 'project_id', 'owner_id', 'runs_as_id', 'enabled', 'paused', 'trigger', 'current_version_id', 'next_run_at'])]
class Rule extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'automation_rules';

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'next_run_at' => 'datetime'];
    }
}
