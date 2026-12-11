<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-import-type Content from Definition
 *
 * @property string $id
 * @property string $automation_rule_id
 * @property int $version_no
 * @property Content $content
 * @property string $created_by
 */
#[Fillable(['automation_rule_id', 'version_no', 'content', 'created_by'])]
class RuleVersion extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'automation_rule_versions';

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'content' => 'array'];
    }
}
