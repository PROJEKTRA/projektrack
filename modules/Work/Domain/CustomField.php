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
 * A field the company added to its tasks.
 *
 * @property string $id
 * @property string $name
 * @property string $kind
 * @property bool $required
 * @property bool $active
 * @property list<array{id: string, name: string, active: bool}>|null $options
 * @property list<string>|null $project_ids
 * @property list<string>|null $type_ids
 * @property int $sort_order
 */
#[Fillable(['name', 'kind', 'required', 'active', 'options', 'project_ids', 'type_ids', 'sort_order'])]
class CustomField extends Model
{
    use BelongsToTenant, HasUlids;

    public const array KINDS = ['text', 'number', 'date', 'select', 'multi_select', 'user'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'active' => 'boolean', 'options' => 'array', 'project_ids' => 'array', 'type_ids' => 'array', 'sort_order' => 'integer'];
    }

    public function asks(string $projectId, ?string $typeId): bool
    {
        return $this->active && ($this->project_ids === null || in_array($projectId, $this->project_ids, true))
            && ($typeId === null || $this->type_ids === null || in_array($typeId, $this->type_ids, true));
    }

    /** Column that holds the values. */
    public function column(): string
    {
        return match ($this->kind) {
            'number' => 'value_number',
            'date' => 'value_date',
            default => 'value_string',
        };
    }
}
