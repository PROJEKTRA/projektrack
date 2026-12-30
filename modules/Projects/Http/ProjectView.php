<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Models\ProjectRole;
use App\Models\User;
use App\Support\Lists;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\ContractBilling;
use Modules\Projects\Contracts\ContractRates;
use Modules\Projects\Domain\BudgetAccess;
use Modules\Projects\Domain\Categories;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Explanations;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\HealthRules;
use Modules\Projects\Domain\Progress;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\RoleQuotas;
use Modules\Projects\Domain\Roundings;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Projects\Domain\WorkPackageAssignee;
use Modules\Projects\Domain\WorkPackageRole;

/**
 * What a user sees of projects. The money budget only with
 * projects.budget.view; sales values, cost and invoiced figures as Figures
 * decides (rates.view_sales, rates.view_cost, invoices.view, and for an API
 * token rates:read and invoices:read).
 *
 * @phpstan-import-type Light from HealthRules
 */
final class ProjectView
{
    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly BookedTime $time,
        private readonly Figures $figures,
        private readonly ProjectFields $fields,
        private readonly BudgetAccess $budgets,
        private readonly ContractBilling $billing,
        private readonly ContractRates $rates,
        private readonly HealthRules $health,
        private readonly Explanations $explanations,
    ) {}

    /**
     * @param  list<Project>  $projects
     * @param  User|null  $user  for the own fields of the list; none without
     * @return list<array<string, mixed>>
     */
    public function rows(array $projects, ?User $user = null): array
    {
        $names = $this->companies->names(array_map(fn (Project $p): string => $p->company_id, $projects));
        $booked = $this->time->minutesByProject(array_map(fn (Project $p): string => $p->id, $projects));

        $may = $user === null ? [] : $this->budgets->of($user, array_map(fn (Project $p): string => $p->id, $projects));

        $lights = $user === null ? [] : $this->health->lights(array_values(array_filter($projects, fn (Project $p): bool => $may[$p->id])), $booked, $user);
        $custom = $user === null ? [] : $this->fields->values(array_map(fn (Project $p): string => $p->id, $projects), $this->fields->visible($user, null));

        return array_map(fn (Project $p): array => [
            ...$p->only(['id', 'number', 'name', 'status', 'billing_model']),
            'company' => $names[$p->company_id] ?? '',
            'booked_minutes' => $booked[$p->id] ?? 0,
            ...self::budget($p, $lights[$p->id] ?? null),
            ...($user === null ? [] : ['fields' => (object) ($custom[$p->id] ?? [])]),
        ], $projects);
    }

    /**
     * @param  bool  $explain  also how the figures are made and what is missing (S-2045)
     * @return array<string, mixed>
     */
    public function details(Project $project, User $user, bool $explain = false): array
    {
        $booked = $this->time->minutesByWorkPackage($project->id);
        $names = User::query()->whereIn('id', ProjectMember::query()->where('project_id', $project->id)->select('user_id'))->get()->keyBy('id');
        $roles = ProjectRole::query()->get()->keyBy('id');
        $assignees = [];
        foreach (WorkPackageAssignee::query()->whereIn('work_package_id', WorkPackage::query()->where('project_id', $project->id)->select('id'))->orderBy('user_id')->get(['work_package_id', 'user_id']) as $a) {
            $assignees[$a->work_package_id][] = $a->user_id;
        }
        $workRoles = [];
        foreach (WorkPackageRole::query()->whereIn('work_package_id', WorkPackage::query()->where('project_id', $project->id)->select('id'))->orderBy('job_role_id')->get(['work_package_id', 'job_role_id']) as $a) {
            $workRoles[$a->work_package_id][] = $a->job_role_id;
        }
        $contracts = Contract::query()->where('project_id', $project->id)->orderBy('number')->get();
        $packages = WorkPackage::query()->where('project_id', $project->id)->orderBy('path')->get();
        // Plan against actual and totals per contract (S-0942, S-0944, S-0945), values only for those who may see them.
        $figures = $this->figures->of($project, $packages, $contracts, $user);
        $money = $user->can('projects.budget.view', $project) && $this->figures->sees($user, $project->id)['sales'];
        $quotas = $user->can('projects.budget.view', $project) ? app(RoleQuotas::class)->of(array_values($contracts->all())) : [];
        $setUp = $this->billing->setUpUrls(Lists::strings($contracts->pluck('id')->all()), $user);
        $inForce = $this->rates->forContracts($project->id, $project->company_id, Lists::strings($contracts->pluck('id')->all()), $user);
        // Its hours have no value while no rate can price them (S-1831).
        $onContract = $contracts->keyBy('id');
        $hourly = $packages->contains(fn (WorkPackage $p): bool => $p->billable && Figures::byTheHour($project, $onContract->get($p->contract_id ?? '')?->contract_type));
        $rateMissing = $hourly && $project->status !== 'closed'
            ? $this->rates->missing($project->id, $project->company_id, Lists::strings($packages->pluck('id')), Lists::strings($packages->pluck('contract_id')->filter()->unique()), Lists::strings($names->keys()), $user)
            : null;
        // Own fields of the parts (S-1811, S-1812): a restricted one only for those who may see it on this project.
        $custom = [];
        foreach (['work_package' => $packages, 'contract' => $contracts] as $object => $parts) {
            $custom[$object] = $this->fields->of($object)->values(Lists::strings($parts->pluck('id')->all()), $this->fields->of($object)->visible($user, $project));
        }
        $rows = [];
        $parents = [];
        $percent = Progress::of($packages);
        $categories = app(Categories::class);
        foreach ($packages as $p) {
            $parents[$p->id] = $p->parent_id;
            $rows[$p->id] = [
                ...$p->only(['id', 'parent_id', 'contract_id', 'wbs_code', 'sort_order', 'name', 'status', 'planned_minutes', 'billable', 'service_category', 'owner_id']),
                // One with packages below it takes theirs (S-1828).
                'percent_complete' => $percent[$p->id],
                'category_name' => $p->service_category === null ? null : $categories->name($p->service_category),
                'assignee_ids' => $assignees[$p->id] ?? [],
                'role_ids' => $workRoles[$p->id] ?? [],
                'start_date' => $p->start_date?->toDateString(),
                'end_date' => $p->end_date?->toDateString(),
                'booked_minutes' => $booked[$p->id] ?? 0,
                'fields' => (object) ($custom['work_package'][$p->id] ?? []),
                ...($figures['packages'][$p->id] ?? []),
            ];
        }
        // A parent shows its own figures and, beside them, those including its sub-packages (P-5).
        foreach (Figures::includingChildren($parents, $rows) as $id => $sums) {
            $rows[$id]['including_children'] = $sums;
        }

        $line = ['booked_minutes' => $this->time->minutesByProject([$project->id])[$project->id] ?? 0, ...$figures['project']];
        $explained = [];
        if ($explain) {
            $own = [];
            foreach ($packages as $p) {
                $own[$p->id] = ['planned_minutes' => $p->planned_minutes, 'booked_minutes' => $booked[$p->id] ?? 0, ...($figures['packages'][$p->id] ?? [])];
            }
            $explained = ['explained' => $this->explanations->of($project, $user, array_values($packages->all()), $own, $figures['contracts'], $line)];
        }

        return [
            ...$explained,
            ...$this->rows([$project])[0],
            ...self::budget($project, $this->budgets->of($user, [$project->id])[$project->id] ? $this->health->lights([$project], $this->time->minutesByProject([$project->id]), $user)[$project->id] : null),
            'company_id' => $project->company_id,
            'rate_missing' => $rateMissing,
            'currency' => $project->currency,
            // What a contract that is "as the client" takes (S-1836), for who makes contracts.
            'client_rounding' => $user->can('projects.contracts.manage', $project) ? app(Roundings::class)->client($project->company_id) : null,
            'amber_percent' => $project->amber_percent,
            // Own fields (BL-052): a restricted one only for those who hold projects.budget.view on this project.
            'fields' => (object) ($this->fields->values([$project->id], $this->fields->visible($user, $project))[$project->id] ?? []),
            'start_date' => $project->start_date?->toDateString(),
            'end_date' => $project->end_date?->toDateString(),
            ...($user->can('projects.budget.view', $project) ? ['budget_minor' => $project->budget_minor] : []),
            'members' => ProjectMember::query()->where('project_id', $project->id)->orderBy('id')->get()->map(fn (ProjectMember $m): array => [
                'id' => $m->id,
                'user_id' => $m->user_id,
                'name' => $names->get($m->user_id)->name ?? '',
                'role' => $this->roleName($roles->get($m->project_role_id)),
                'left_on' => $m->left_on?->toDateString(),
            ])->all(),
            'contracts' => $contracts->map(fn (Contract $c): array => [
                ...$c->only(['id', 'number', 'contract_type', 'status', 'rounding_minutes', 'minimum_minutes']),
                ...($user->can('projects.budget.view', $project) ? ['budget_minutes' => $c->budget_minutes, 'budget_warnings' => $c->warnings()] : []),
                ...($money ? ['budget_minor' => $c->budget_minor] : []),
                'start_date' => $c->start_date?->toDateString(),
                'end_date' => $c->end_date?->toDateString(),
                'fields' => (object) ($custom['contract'][$c->id] ?? []),
                ...(isset($quotas[$c->id]) ? ['quotas' => $quotas[$c->id], 'not_running' => app(RoleQuotas::class)->notRunning($c)] : []),
                'totals' => $figures['contracts'][$c->id] ?? [],
                'invoice_url' => $setUp[$c->id] ?? null,
                'rates' => $inForce[$c->id] ?? null,
            ])->all(),
            'work_packages' => array_values($rows),
            // Plan and actual of the whole project (S-1917).
            'totals' => $line,
            'wbs_seen' => WorkBreakdown::order($packages),
        ];
    }

    /**
     * The hour budget, the health and why it is so (S-1921), only for those who may see the
     * budget of the project (BL-124): left out, never blanked.
     *
     * @param  Light|null  $light  null without that right
     * @return array<string, mixed>
     */
    private static function budget(Project $project, ?array $light): array
    {
        return $light === null ? [] : ['budget_minutes' => $project->budget_minutes, 'health' => $light['health'], 'health_reasons' => $light['reasons'], 'health_unknown' => $light['unknown']];
    }

    public function roleName(?ProjectRole $role): string
    {
        return $role === null ? '' : $role->label();
    }
}
