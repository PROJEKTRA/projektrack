<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A kind of request with questions of its own (S-1894).
 *
 * @property string $id
 * @property string $tenant_id
 * @property array<string, string> $name by language
 * @property array<string, string>|null $description by language
 * @property string $icon
 * @property string|null $issue_type_id
 * @property string $priority
 * @property list<array{id: string, kind: string, label: array<string, string>, options: list<array{id: string, label: array<string, string>}>, required: bool, field_id: string|null}> $questions
 * @property list<string>|null $skills somebody needs for it (S-2002)
 * @property bool $only_requester
 * @property bool $active
 * @property int $sort_order
 */
#[Fillable(['name', 'description', 'icon', 'issue_type_id', 'priority', 'questions', 'skills', 'only_requester', 'active', 'sort_order'])]
class RequestType extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['name' => 'array', 'description' => 'array', 'questions' => 'array', 'skills' => 'array', 'only_requester' => 'boolean', 'active' => 'boolean', 'sort_order' => 'integer'];
    }
}
