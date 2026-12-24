<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Models\User;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Modules\Rates\Contracts\RoleRates;

final class AgreedRates implements RoleRates
{
    public function __construct(private readonly Rates $rates, private readonly ExchangeRates $exchange) {}

    public function roles(string $currency, string $date, ?string $companyId = null): array
    {
        $rules = RateRule::query()->whereDate('valid_from', '<=', $date)
            ->where(fn (Builder $q) => $q->where(fn (Builder $all) => $all->whereIn('scope', ['job_role', 'tenant'])->whereNull('job_role_id'))
                ->when($companyId !== null, fn (Builder $q) => $q->orWhere(fn (Builder $own) => $own->where('scope', 'company')->where('scope_id', $companyId))))
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))->orderBy('valid_from')->get();
        $rate = function (string $roleId, string $kind) use ($rules, $currency, $date): ?string {
            $of = $rules->where('kind', $kind);
            $own = $of->where('scope', 'company');
            // The order time is priced in: the client, there the rate of the role before the one for everybody, then the role, then the company.
            $rule = $own->where('job_role_id', $roleId)->last() ?? $own->whereNull('job_role_id')->last()
                ?? $of->where('scope', 'job_role')->where('scope_id', $roleId)->last() ?? $of->where('scope', 'tenant')->last();
            $factor = $rule === null ? null : $this->exchange->on($rule->currency, $currency, $date);

            return $factor === null ? null : (string) BigRational::of($rule->rate)->multipliedBy($factor)->toScale(4, RoundingMode::HalfUp);
        };

        return array_values(JobRole::query()->orderBy('name')->orderBy('id')->get()
            ->map(fn (JobRole $r): array => ['id' => $r->id, 'name' => $r->name, 'sales' => $rate($r->id, 'sales'), 'cost' => $rate($r->id, 'cost'), 'retired' => $r->retired_at !== null])->all());
    }

    public function hold(array $roleIds): array
    {
        return JobRole::hold($roleIds);
    }

    public function agree(string $workPackageId, string $rate, string $currency, string $from, User $actor): void
    {
        $this->rates->add('work_package', $workPackageId, $rate, $currency, $from, $actor);
    }
}
