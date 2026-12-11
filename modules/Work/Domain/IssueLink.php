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
 * The source blocks, duplicates or relates to the target.
 *
 * @property string $id
 * @property string $kind
 * @property string $source_id
 * @property string $target_id
 */
#[Fillable(['kind', 'source_id', 'target_id'])]
class IssueLink extends Model
{
    use BelongsToTenant, HasUlids;

    /** Kind as read from the source => from the target. */
    public const array KINDS = ['blocks' => 'blocked_by', 'duplicates' => 'duplicated_by', 'relates' => 'relates'];
}
