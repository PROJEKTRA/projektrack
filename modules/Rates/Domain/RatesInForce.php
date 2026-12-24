<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Crm\Contracts\ClientRates;
use Modules\Projects\Contracts\ContractRates;

/**
 * Per job role the sales rate that holds today for a client or a contract, and the level it comes from
 * (S-1721), in the order time is priced in. A rate of one person or one work package is not part of it.
 */
final class RatesInForce implements ClientRates, ContractRates
{
    public function __construct(
        private readonly TenantModules $modules,
        private readonly TenantContext $tenant,
    ) {}

    public function of(string $companyId, User $user): ?array
    {
        if (! $this->may($user)) {
            return null;
        }
        $scopes = ['company' => $companyId];

        return ['rows' => $this->rows($scopes, $this->rules([$scopes]), $this->roles()), 'add_url' => route('rates.index', ['company' => $companyId], absolute: false)];
    }

    public function forContracts(string $projectId, string $companyId, array $contractIds, User $user): array
    {
        if ($contractIds === [] || ! $this->may($user)) {
            return [];
        }
        $scopes = [];
        foreach ($contractIds as $id) {
            $scopes[$id] = ['contract' => $id, 'project' => $projectId, 'company' => $companyId];
        }
        // The same number of queries for one contract and for many.
        $rules = $this->rules(array_values($scopes));
        $roles = $this->roles();
        $result = [];
        foreach ($scopes as $id => $of) {
            $result[$id] = ['rows' => $this->rows($of, $rules, $roles), 'add_url' => route('rates.index', ['contract' => $id], absolute: false)];
        }

        return $result;
    }

    private function may(User $user): bool
    {
        return $this->modules->isEnabled('rates') && $user->can('rates.manage') && $user->can('rates.view_sales');
    }

    /** @return Collection<int, JobRole> */
    private function roles(): Collection
    {
        return JobRole::query()->whereNull('retired_at')->orderBy('name')->limit(500)->get();
    }

    /**
     * The sales rules of today that may count for any of the sets of levels.
     *
     * @param  list<array<string, string>>  $sets
     * @return Collection<int, RateRule>
     */
    private function rules(array $sets): Collection
    {
        $today = now($this->tenant->current()->timezone)->toDateString();

        return RateRule::query()->where('kind', 'sales')->whereDate('valid_from', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->where(function (Builder $q) use ($sets): void {
                $q->whereIn('scope', ['tenant', 'job_role']);
                foreach (['contract', 'project', 'company'] as $scope) {
                    $ids = array_values(array_unique(array_filter(array_map(fn (array $s): ?string => $s[$scope] ?? null, $sets))));
                    if ($ids !== []) {
                        $q->orWhere(fn (Builder $one) => $one->where('scope', $scope)->whereIn('scope_id', $ids));
                    }
                }
            })->orderBy('valid_from')->get();
    }

    /**
     * @param  array<string, string>  $scopes
     * @param  Collection<int, RateRule>  $rules
     * @param  Collection<int, JobRole>  $roles
     * @return list<array{role: string, rate: string, currency: string, level: string}>
     */
    private function rows(array $scopes, Collection $rules, Collection $roles): array
    {
        $rows = [];
        foreach ($roles as $role) {
            foreach (RateRule::SCOPES as $scope) {
                $level = $rules->filter(fn (RateRule $r): bool => $r->scope === $scope && match ($scope) {
                    'tenant' => $r->job_role_id === null || $r->job_role_id === $role->id,
                    'job_role' => $r->scope_id === $role->id,
                    default => $r->scope_id === ($scopes[$scope] ?? null) && ($r->job_role_id === null || $r->job_role_id === $role->id),
                });
                // Within a level the rule of the role comes before the one for everybody.
                $rule = $level->where('job_role_id', $role->id)->last() ?? $level->last();
                if ($rule instanceof RateRule) {
                    $rows[] = ['role' => $role->name, 'rate' => (string) $rule->rate, 'currency' => $rule->currency, 'level' => $scope];
                    break;
                }
            }
        }

        return $rows;
    }
}
