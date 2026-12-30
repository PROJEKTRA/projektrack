<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\JobRoleCatalog;

/**
 * Hours of contracts, of a job role or of the whole contract (S-1908): what is planned, used and left (S-1841). Approved working time before
 * rounding counts, as for the budget of hours; hours left are not carried over, and nobody is stopped.
 *
 * @phpstan-type Quota array{job_role_id: string|null, role: string, period: string, from: string|null, to: string|null, minutes: int, used_minutes: int, waiting_minutes: int|null, left_minutes: int, part: bool}
 */
final readonly class RoleQuotas
{
    public function __construct(private ApprovedMinutes $approved, private JobRoleCatalog $roles, private TenantContext $tenant, private AuditLog $audit, private Budgets $budgets) {}

    /**
     * The quotas of these contracts in the month, quarter and term of today; those of job roles only while these are switched on.
     * What waits for approval is told of a whole contract only.
     *
     * @param  list<Contract>  $contracts
     * @return array<string, list<Quota>> by contract
     */
    public function of(array $contracts): array
    {
        $out = array_fill_keys(array_map(fn (Contract $c): string => $c->id, $contracts), []);
        if ($out === []) {
            return $out;
        }
        $quotas = $this->counted(ContractRoleQuota::query())->whereIn('contract_id', array_keys($out))->get();
        $names = $this->roles->names(array_values(array_unique(Lists::strings($quotas->pluck('job_role_id')))));
        $today = now($this->tenant->current()->timezone)->toDateString();
        $used = $open = [];
        foreach (ContractRoleQuota::PERIODS as $period) {
            $of = $quotas->where('period', $period)->map(fn (ContractRoleQuota $q): string => $q->contract_id)->unique()->values()->all();
            [$from, $to] = ContractRoleQuota::span($period, $today);
            $used[$period] = $of === [] ? [] : $this->approved->byRole(array_values($of), $from, $to);
            $whole = Lists::strings($quotas->where('period', $period)->whereNull('job_role_id')->pluck('contract_id'));
            $open[$period] = $whole === [] || $from === null || $to === null ? [] : $this->approved->openByContract($whole, $from, $to);
        }
        foreach ($contracts as $contract) {
            $starts = $contract->start_date?->toDateString();
            foreach ($quotas->where('contract_id', $contract->id) as $q) {
                [$from, $to] = ContractRoleQuota::span($q->period, $today);
                $minutes = $q->used($used[$q->period][$contract->id] ?? []);
                $out[$contract->id][] = [
                    'job_role_id' => $q->job_role_id, 'role' => $names[(string) $q->job_role_id] ?? '', 'period' => $q->period, 'from' => $from, 'to' => $to,
                    'minutes' => $q->quota_minutes, 'used_minutes' => $minutes, 'waiting_minutes' => $q->job_role_id === null ? $open[$q->period][$contract->id] ?? 0 : null, 'left_minutes' => $q->quota_minutes - $minutes,
                    // The contract starts after the first day of the period: it has the full quota all the same.
                    'part' => $starts !== null && $from !== null && $starts > $from && $starts <= $to,
                ];
            }
            usort($out[$contract->id], fn (array $a, array $b): int => [$a['role'], array_search($a['period'], ContractRoleQuota::PERIODS, true)] <=> [$b['role'], array_search($b['period'], ContractRoleQuota::PERIODS, true)]);
        }

        return $out;
    }

    /**
     * Why a contract offers none of its hours today. What was used of them stays.
     *
     * @return array{why: string, on: string|null}|null
     */
    public function notRunning(Contract $contract): ?array
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        [$start, $end] = [$contract->start_date?->toDateString(), $contract->end_date?->toDateString()];

        return match (true) {
            $end !== null && $end < $today => ['why' => 'ended', 'on' => $end],
            $contract->status !== 'active' => ['why' => 'closed', 'on' => null],
            $start !== null && $start > $today => ['why' => 'not_started', 'on' => $start],
            default => null,
        };
    }

    /**
     * @param  Builder<ContractRoleQuota>  $query
     * @return Builder<ContractRoleQuota> without those of job roles while these are switched off
     */
    private function counted(Builder $query): Builder
    {
        return $this->roles->enabled() ? $query : $query->whereNull('job_role_id');
    }

    /**
     * Sets all quotas of a contract; what is not named goes. One that changed warns again from its first percentage on.
     *
     * @param  list<array{job_role_id: string|null, period: string, minutes: int}>  $quotas  without a job role: the whole contract
     */
    public function put(Contract $contract, array $quotas, User $actor): void
    {
        DB::transaction(function () use ($contract, $quotas, $actor): void {
            Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $before = [];
            // Those of job roles stay as they are while nobody can see them.
            foreach ($this->counted(ContractRoleQuota::query())->where('contract_id', $contract->id)->orderBy('id')->get() as $q) {
                $before["{$q->job_role_id}|{$q->period}"] = $q;
            }
            // A role that has hours here already may stay, also one that is no longer offered.
            $new = array_values(array_unique(array_diff(Lists::strings(array_column($quotas, 'job_role_id')), array_map(fn (ContractRoleQuota $q): string => (string) $q->job_role_id, array_values($before)))));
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
                if ($quota['job_role_id'] === null && $quota['period'] === 'term') {
                    throw ValidationException::withMessages(['quotas' => __('projects:quota.whole_term')]);
                }
                $row = $before[$key] ?? new ContractRoleQuota(['contract_id' => $contract->id, 'job_role_id' => $quota['job_role_id'], 'period' => $quota['period']]);
                $row->quota_minutes = $quota['minutes'];
                if ($row->isDirty()) {
                    // What was told for months and quarters that are over stays told.
                    $row->told = array_diff_key($row->told ?? [], array_flip([$first = ContractRoleQuota::span($quota['period'], $today)[0] ?? 'term', "rules:{$first}"]));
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
