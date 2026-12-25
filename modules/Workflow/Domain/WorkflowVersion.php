<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A published version; it never changes.
 *
 * @property string $id
 * @property string $workflow_definition_id
 * @property int $version_no
 * @property array{statuses: list<array{key: string, name: string, category: string, x?: int, y?: int}>, transitions: list<array{key: string, name: string, from: list<string>, to: string, who: string, require: list<string>, assign: string, roles?: list<string>, other?: bool, tell?: list<string>}>} $content
 * @property string|null $published_by null for a shipped one
 * @property CarbonInterface $created_at
 */
#[Fillable(['workflow_definition_id', 'version_no', 'content', 'published_by'])]
class WorkflowVersion extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A published workflow version does not change.'));
    }

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'content' => 'array'];
    }
}
