<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A step of "Getting started" the tenant skipped (S-0936).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $step string key of the step label
 */
#[Fillable(['step'])]
class SkippedStep extends Model
{
    use BelongsToTenant, HasUlids;
}
