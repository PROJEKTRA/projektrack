<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $kind
 * @property string $scope
 * @property string|null $scope_id
 * @property string $mode
 * @property string $value
 * @property string|null $currency
 * @property CarbonInterface $valid_from
 * @property CarbonInterface|null $valid_to
 */
#[Fillable(['kind', 'scope', 'scope_id', 'mode', 'value', 'currency', 'valid_from', 'valid_to'])]
class SurchargeRule extends Model
{
    use BelongsToTenant, HasUlids;

    /** Kinds the day decides, and kinds only a work package can stand for: time entries have no clock time. */
    public const array BY_DAY = ['saturday', 'sunday', 'holiday'];

    public const array BY_PACKAGE = ['night', 'on_call'];

    /** The most specific first. */
    public const array SCOPES = ['work_package', 'project', 'company', 'tenant'];

    protected function casts(): array
    {
        return ['value' => 'decimal:4', 'valid_from' => 'date', 'valid_to' => 'date'];
    }
}
