<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\Permissions;
use App\Automation\Happened;
use App\Models\ProjectRole;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Projects\Contracts\BudgetWatch;

final class Budgets implements BudgetWatch
{
    public const array THRESHOLDS = [70, 90, 100];

    public function __construct(private readonly Permissions $permissions, private readonly MoneyBudget $money) {}

    public function approved(string $contractId, callable $minutes): void
    {
        $contract = Contract::query()->whereKey($contractId)->lockForUpdate()->first();
        if ($contract === null) {
            return;
        }
        if (($contract->budget_minutes ?? 0) > 0) {
            $this->tell($contract, 'hours', $minutes(), $contract->budget_minutes ?? 0);
        }
        $this->money($contract->project_id, $contract->id);
    }

    public function spent(string $projectId): void
    {
        $this->money($projectId);
    }

    /** Once everything is stored: only then an approval at the same moment is counted, too. Trouble here undoes no approval. */
    private function money(string $projectId, ?string $contractId = null): void
    {
        DB::afterCommit(fn () => rescue(function () use ($projectId, $contractId): void {
            $contracts = Contract::query()->where('project_id', $projectId)->where('budget_minor', '>', 0)->when($contractId !== null, fn (Builder $q) => $q->whereKey($contractId))->pluck('id');
            foreach ($contracts as $id) {
                DB::transaction(function () use ($id): void {
                    $contract = Contract::query()->whereKey($id)->lockForUpdate()->first();
                    $project = $contract === null ? null : Project::query()->find($contract->project_id);
                    if ($contract !== null && $project !== null) {
                        $this->tell($contract, 'money', $this->money->used($contract, $project->currency), $contract->budget_minor ?? 0);
                    }
                }, 3);
            }
        }));
    }

    /** @param  'hours'|'money'  $budget */
    private function tell(Contract $contract, string $budget, int $used, int $of): void
    {
        $due = self::due($contract->id, [$budget], $contract->warnings(), $used, $of);
        // Rules choose from 70, 90 and 100 percent, whatever the contract warns at (S-1826).
        $rules = self::due($contract->id, ["{$budget}_rules", $budget], array_values(array_unique([...self::THRESHOLDS, ...$contract->warnings()])), $used, $of, $due);
        if ($due !== []) {
            // Several thresholds at once are one notice, with the highest.
            $notice = new BudgetReached($contract->number, max($due), $contract->project_id, $budget);
            DB::afterCommit(fn () => $this->recipients($contract, $budget)->each(fn (User $u) => $u->notify($notice)));
        }
        if ($rules !== []) {
            event(new Happened($budget === 'money' ? 'projects.budget_money' : 'projects.budget', null, $contract->project_id, null, ['reached' => array_map(strval(...), $rules)], ['budget.contract' => $contract->number, 'budget.percent' => (string) max($rules), 'budget.project' => Project::query()->find($contract->project_id)->name ?? '']));
        }
    }

    /**
     * The percentages reached that were not told yet, and remembers them.
     *
     * @param  non-empty-list<string>  $kinds  what is remembered: the first is written, all are read
     * @param  list<int>  $at
     * @param  list<int>  $new  told a moment ago under another kind: not told before
     * @return list<int>
     */
    private static function due(string $contractId, array $kinds, array $at, int $used, int $of, array $new = []): array
    {
        $told = ContractBudgetAlert::query()->where('contract_id', $contractId)->whereIn('budget', $kinds)->where(fn (Builder $q) => $q->where('budget', $kinds[0])->orWhereNotIn('threshold_pct', $new))->max('threshold_pct');
        $told = is_numeric($told) ? (int) $told : 0;
        // Below the highest one that was told nothing is news, also when the warnings were changed since.
        $due = array_values(array_filter($at, fn (int $t): bool => $t > $told && $used * 100 >= $of * $t));
        foreach ($due as $threshold) {
            ContractBudgetAlert::query()->create(['contract_id' => $contractId, 'budget' => $kinds[0], 'threshold_pct' => $threshold]);
        }

        return $due;
    }

    /** @return Collection<int, User> project leads of the project and everyone who manages contracts and may see the budget (BL-124); of them for money only who may see values */
    private function recipients(Contract $contract, string $budget): Collection
    {
        $lead = ProjectRole::query()->where('key', 'project_lead')->first();
        $today = now(app(TenantContext::class)->current()->timezone)->toDateString();
        $leads = Lists::strings(ProjectMember::query()->where('project_id', $contract->project_id)->where('project_role_id', $lead?->id)
            ->where(fn (Builder $q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $today))
            ->where(fn (Builder $q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $today))
            ->pluck('user_id'));

        return User::query()->where('user_type', '!=', 'portal')->get()
            ->filter(fn (User $u): bool => in_array($u->id, $leads, true) || ($this->permissions->allows($u, 'projects.contracts.manage') && $this->permissions->allows($u, 'projects.budget.view', $contract->project_id)))
            ->filter(fn (User $u): bool => $budget === 'hours' || ($this->permissions->allows($u, 'projects.budget.view', $contract->project_id) && $this->money->sees($u, $contract->project_id)))->values();
    }
}
