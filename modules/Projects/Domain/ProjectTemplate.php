<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A project template of the company (PRD-TPL-01).
 *
 * @property string $id
 * @property array<array-key, mixed> $payload
 * @property array<array-key, mixed> $outline what the gallery shows of it, in the shape of the payload
 */
#[Fillable(['payload', 'outline'])]
class ProjectTemplate extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['payload' => 'array', 'outline' => 'array'];
    }

    /**
     * The payload without all the gallery does not show: 200 whole ones could fill the memory (BL-173).
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function outlineOf(array $payload): array
    {
        $rows = fn (mixed $list, string ...$keep): array => array_values(array_map(fn (array $row): array => array_intersect_key($row, array_flip($keep)), array_filter(is_array($list) ? $list : [], is_array(...))));
        $parts = is_array($payload['parts'] ?? null) ? $payload['parts'] : [];
        $of = fn (string $part, string $list): mixed => is_array($parts[$part] ?? null) ? $parts[$part][$list] ?? null : null;

        return [
            ...array_intersect_key($payload, array_flip(['name', 'description', 'category', 'billing_model'])),
            'team' => $rows($payload['team'] ?? null, 'role', 'name', 'count'),
            'packages' => $rows($payload['packages'] ?? null, 'name', 'end'), 'milestones' => $rows($payload['milestones'] ?? null, 'day'),
            'parts' => ['work' => ['tasks' => $rows($of('work', 'tasks'))], 'automation' => ['rules' => $rows($of('automation', 'rules'))]],
        ];
    }
}
