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
 * Within what time the company answers and solves (S-1899): for all, for a customer, or for a contract.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $service_hours_id
 * @property string $scope "all", "company:ID" or "contract:ID"
 * @property array<string, array{reply: int|null, solve: int|null}> $targets minutes by priority; null for none
 * @property int $warn_percent
 * @property int|null $nobody_minutes after which rules hear that nobody has a request (S-1911)
 */
#[Fillable(['service_hours_id', 'scope', 'targets', 'warn_percent', 'nobody_minutes'])]
class TargetSet extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'service_target_sets';

    protected function casts(): array
    {
        return ['targets' => 'array', 'warn_percent' => 'integer', 'nobody_minutes' => 'integer'];
    }
}
