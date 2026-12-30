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
 * @property string|null $scope the project it was written for, or 'company'; null when that is not known any more
 * @property string $created_by
 */
#[Fillable(['automation_rule_id', 'version_no', 'content', 'scope', 'created_by'])]
class RuleVersion extends Model
{
    use BelongsToTenant, HasUlids;

    /** The scope of a rule for all projects. */
    public const string COMPANY = 'company';

    protected $table = 'automation_rule_versions';

    /** Where the right to read its runs is asked for; what is not known any more only the whole company answers for. */
    public function projectId(): ?string
    {
        return $this->scope === self::COMPANY ? null : $this->scope;
    }

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'content' => 'array'];
    }
}
