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
 * One run of a rule: done, failed, skipped (its condition did not hold),
 * stopped (a limit) or waiting.
 *
 * @phpstan-type Entry array{do: string, what: string, ok: bool}
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $automation_rule_id
 * @property int $version_no
 * @property string $status
 * @property string|null $item
 * @property string|null $item_id
 * @property string|null $about trigger and item of what else its texts tell of
 * @property string|null $actor_id
 * @property list<Entry> $log
 * @property array<string, mixed>|null $state
 * @property CarbonInterface|null $resume_at
 * @property string|null $wake
 * @property CarbonInterface|null $finished_at
 * @property CarbonInterface $created_at
 */
#[Fillable(['automation_rule_id', 'version_no', 'status', 'item', 'item_id', 'about', 'actor_id', 'log', 'state', 'resume_at', 'wake', 'finished_at'])]
class Run extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'automation_runs';

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'log' => 'array', 'state' => 'encrypted:array', 'resume_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
