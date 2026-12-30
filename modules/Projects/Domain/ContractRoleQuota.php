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
 * Hours planned in a contract, of a job role (S-1841) or, without one, of everybody for each month or quarter
 * (S-1908): inside the company, no promise to the customer (ADR-0010).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $contract_id
 * @property string|null $job_role_id null: the whole contract
 * @property string $period
 * @property int $quota_minutes
 * @property array<string, int>|null $told first day of a period => the highest percentage told for it; with "rules:" in front, told to rules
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

    /** @param array<string, int> $byRole minutes of the contract by job role, as ApprovedMinutes::byRole() counts them */
    public function used(array $byRole): int
    {
        return $this->job_role_id === null ? array_sum($byRole) : $byRole[$this->job_role_id] ?? 0;
    }

    protected function casts(): array
    {
        return ['quota_minutes' => 'integer', 'told' => 'array'];
    }
}
