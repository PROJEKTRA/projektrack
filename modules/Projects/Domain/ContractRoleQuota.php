<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Hours of a job role planned in a contract (S-1841): inside the company, no promise to the customer (ADR-0010).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $contract_id
 * @property string $job_role_id
 * @property string $period
 * @property int $quota_minutes
 * @property array<string, int>|null $told first day of a period => the highest percentage told for it
 */
#[Fillable(['contract_id', 'job_role_id', 'period', 'quota_minutes', 'told'])]
class ContractRoleQuota extends Model
{
    use BelongsToTenant, HasUlids;

    public const array PERIODS = ['month', 'quarter', 'term'];

    /** @return array{0: string|null, 1: string|null} first and last day of the period a day falls in; none for the whole term */
    public static function span(string $period, string $day): array
    {
        $on = CarbonImmutable::parse($day, 'UTC');

        return match ($period) {
            'month' => [$on->startOfMonth()->toDateString(), $on->endOfMonth()->toDateString()],
            'quarter' => [$on->startOfQuarter()->toDateString(), $on->endOfQuarter()->toDateString()],
            default => [null, null],
        };
    }

    protected function casts(): array
    {
        return ['quota_minutes' => 'integer', 'told' => 'array'];
    }
}
