<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\JobRoleCatalog;

/**
 * Hours of job roles in contracts: what is planned, used and left (S-1841). Approved working time before
 * rounding counts, as for the budget of hours; hours left are not carried over, and nobody is stopped.
 *
 * @phpstan-type Quota array{job_role_id: string, role: string, period: string, from: string|null, to: string|null, minutes: int, used_minutes: int, left_minutes: int, part: bool}
 */
final readonly class RoleQuotas
{
    public function __construct(private ApprovedMinutes $approved, private JobRoleCatalog $roles, private TenantContext $tenant, private AuditLog $audit, private Budgets $budgets) {}

    /**
     * The quotas of these contracts in the month, quarter and term of today; none while job roles are switched off.
     *
     * @param  list<Contract>  $contracts
     * @return array<string, list<Quota>> by contract
     */
    public function of(array $contracts): array
    {
        $out = array_fill_keys(array_map(fn (Contract $c): string => $c->id, $contracts), []);
        if ($out === [] || ! $this->roles->enabled()) {
            return $out;
        }
        $quotas = ContractRoleQuota::query()->whereIn('contract_id', array_keys($out))->get();
        $names = $this->roles->names(array_values(array_unique($quotas->map(fn (ContractRoleQuota $q): string => $q->job_role_id)->all())));
        $today = now($this->tenant->current()->timezone)->toDateString();
        $used = [];
        foreach (ContractRoleQuota::PERIODS as $period) {
            $of = $quotas->where('period', $period)->map(fn (ContractRoleQuota $q): string => $q->contract_id)->unique()->values()->all();
            $used[$period] = $of === [] ? [] : $this->approved->byRole(array_values($of), ...ContractRoleQuota::span($period, $today));
        }
        foreach ($contracts as $contract) {
            $starts = $contract->start_date?->toDateString();
            foreach ($quotas->where('contract_id', $contract->id) as $q) {
                [$from, $to] = ContractRoleQuota::span($q->period, $today);
                $minutes = $used[$q->period][$contract->id][$q->job_role_id] ?? 0;
                $out[$contract->id][] = [
                    'job_role_id' => $q->job_role_id, 'role' => $names[$q->job_role_id] ?? '', 'period' => $q->period, 'from' => $from, 'to' => $to,
                    'minutes' => $q->quota_minutes, 'used_minutes' => $minutes, 'left_minutes' => $q->quota_minutes - $minutes,
                    // The contract starts after the first day of the period: it has the full quota all the same.
                    'part' => $starts !== null && $from !== null && $starts > $from && $starts <= $to,
                ];
            }
            usort($out[$contract->id], fn (array $a, array $b): int => [$a['role'], array_search($a['period'], ContractRoleQuota::PERIODS, true)] <=> [$b['role'], array_search($b['period'], ContractRoleQuota::PERIODS, true)]);
        }

        return $out;
    }

    /**
     * Sets all quotas of a contract; what is not named goes. One that changed warns again from its first percentage on.
     *
     * @param  list<array{job_role_id: string, period: string, minutes: int}>  $quotas
     */
    public function put(Contract $contract, array $quotas, User $actor): void
    {
        DB::transaction(function () use ($contract, $quotas, $actor): void {
            Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $before = [];
            foreach (ContractRoleQuota::query()->where('contract_id', $contract->id)->orderBy('id')->get() as $q) {
                $before["{$q->job_role_id}|{$q->period}"] = $q;
            }
            // A role that has hours here already may stay, also one that is no longer offered.
            $new = array_values(array_unique(array_diff(array_column($quotas, 'job_role_id'), array_map(fn (ContractRoleQuota $q): string => $q->job_role_id, array_values($before)))));
            // Held until the end, so none of them is deleted while the contract takes it.
            if (array_diff($new, array_column($this->roles->options(), 'id')) !== [] || ($new !== [] && count($this->roles->hold($new)) !== count($new))) {
                throw ValidationException::withMessages(['quotas' => __('projects:errors.unknown_role')]);
            }
            $said = fn (ContractRoleQuota $q): array => ['job_role_id' => $q->job_role_id, 'period' => $q->period, 'minutes' => $q->quota_minutes];
            $was = array_map($said, array_values($before));
            $is = [];
            $today = now($this->tenant->current()->timezone)->toDateString();
            foreach ($quotas as $quota) {
                $key = "{$quota['job_role_id']}|{$quota['period']}";
                if (isset($is[$key])) {
                    throw ValidationException::withMessages(['quotas' => __('projects:quota.twice')]);
                }
                $row = $before[$key] ?? new ContractRoleQuota(['contract_id' => $contract->id, 'job_role_id' => $quota['job_role_id'], 'period' => $quota['period']]);
                $row->quota_minutes = $quota['minutes'];
                if ($row->isDirty()) {
                    // What was told for months and quarters that are over stays told.
                    $row->told = array_diff_key($row->told ?? [], [ContractRoleQuota::span($quota['period'], $today)[0] ?? 'term' => 0]);
                    $row->save();
                }
                $is[$key] = $said($row);
            }
            ContractRoleQuota::query()->whereIn('id', array_map(fn (ContractRoleQuota $q): string => $q->id, array_values(array_diff_key($before, $is))))->delete();
            if ($was != array_values($is)) {
                $this->audit->record('projects.contract.updated', $contract, ['fields' => ['role_quotas'], 'before' => $was, 'after' => array_values($is)], $actor);
                // Hours may be used up already when they are entered.
                $this->budgets->roles($contract->id, []);
            }
        });
    }
}
