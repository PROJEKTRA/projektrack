<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * @phpstan-import-type Bookable from ProjectDirectory
 */
final class Directory implements ProjectDirectory
{
    public function bookable(string $userId, string $onDate): array
    {
        return array_values($this->describe($this->ofRoles($userId, $this->open($userId, $onDate)->get())));
    }

    public function bookableBetween(string $userId, string $from, string $to): array
    {
        return array_values($this->describe($this->ofRoles($userId, $this->packages(Lists::strings($this->joined($userId, $from, $to)->pluck('id')->all()))->get())));
    }

    public function mayBook(string $userId, string $workPackageId, string $onDate): bool
    {
        return $this->ofRoles($userId, $this->open($userId, $onDate)->whereKey($workPackageId)->get())->isNotEmpty();
    }

    public function packageRoles(string $workPackageId): array
    {
        return Lists::strings(WorkPackageRole::query()->where('work_package_id', $workPackageId)->orderBy('job_role_id')->pluck('job_role_id'));
    }

    /**
     * A package assigned to work roles is for people who hold one of them in its project, and for those it names (S-1710);
     * one without roles is open as before. Where the rates module is off nothing narrows.
     *
     * @param  Collection<int, WorkPackage>  $packages
     * @return Collection<int, WorkPackage>
     */
    private function ofRoles(string $userId, Collection $packages): Collection
    {
        $catalog = app(JobRoleCatalog::class);
        if ($packages->isEmpty() || ! $catalog->enabled()) {
            return $packages;
        }
        $ids = $packages->pluck('id')->all();
        $roles = [];
        foreach (WorkPackageRole::query()->whereIn('work_package_id', $ids)->get(['work_package_id', 'job_role_id']) as $row) {
            $roles[$row->work_package_id][] = $row->job_role_id;
        }
        if ($roles === []) {
            return $packages;
        }
        $named = Lists::strings(WorkPackageAssignee::query()->whereIn('work_package_id', array_keys($roles))->where('user_id', $userId)->pluck('work_package_id'));
        $held = [];

        return $packages->filter(function (WorkPackage $package) use ($roles, $named, $catalog, $userId, &$held): bool {
            if (! isset($roles[$package->id]) || in_array($package->id, $named, true)) {
                return true;
            }
            $held[$package->project_id] ??= $catalog->held($userId, $package->project_id);

            return array_intersect($roles[$package->id], $held[$package->project_id]) !== [];
        })->values();
    }

    public function workPackages(array $ids): array
    {
        return $this->describe(WorkPackage::query()->whereIn('id', $ids)->get());
    }

    public function projects(array $ids): array
    {
        return $this->list(Project::query()->whereIn('id', $ids)->get());
    }

    public function active(): array
    {
        return array_values($this->list(Project::query()->where('status', 'active')->orderBy('name')->get()));
    }

    public function all(): array
    {
        return array_values($this->list(Project::query()->orderBy('name')->get()));
    }

    public function contractOf(string $workPackageId): ?string
    {
        return WorkPackage::query()->findOrFail($workPackageId)->contract_id;
    }

    public function contract(string $id): ?array
    {
        $c = Contract::query()->find($id);

        return $c === null ? null : ['id' => $c->id, 'number' => $c->number, 'project_id' => $c->project_id, 'budget_minutes' => $c->budget_minutes];
    }

    public function agreedContracts(string $projectId): array
    {
        return Lists::strings(Contract::query()->where('project_id', $projectId)->whereIn('contract_type', Figures::AGREED)->pluck('id'));
    }

    public function retainers(?array $ids = null): array
    {
        $query = Contract::query()->whereIn('contract_type', ['retainer', 'maintenance'])->orderBy('number')->orderBy('id');
        $ids === null ? $query->where('status', 'active') : $query->whereIn('id', $ids);

        return $this->withCompanies($query->limit(500)->get());
    }

    public function contracts(?array $ids = null): array
    {
        return $this->withCompanies(Contract::query()->when($ids !== null, fn (Builder $q) => $q->whereIn('id', $ids))->orderBy('number')->orderBy('id')->get());
    }

    /**
     * @param  Collection<int, Contract>  $contracts
     * @return array<string, array{id: string, number: string, company_id: string, active: bool, start_date: string|null, end_date: string|null}>
     */
    private function withCompanies(Collection $contracts): array
    {
        $projects = Project::query()->whereIn('id', $contracts->pluck('project_id'))->get(['id', 'tenant_id', 'company_id'])->keyBy('id');
        $result = [];
        foreach ($contracts as $c) {
            $result[$c->id] = [
                'id' => $c->id, 'number' => $c->number, 'company_id' => $projects[$c->project_id]->company_id, 'active' => $c->status === 'active',
                'start_date' => $c->start_date?->toDateString(), 'end_date' => $c->end_date?->toDateString(),
            ];
        }

        return $result;
    }

    public function outline(array $projectIds): array
    {
        [$packages, $contracts, $members] = [[], [], []];
        $s = fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        // Plain rows (tenant scope applied), no models: every active project at once (performance budget).
        foreach (WorkPackage::query()->whereIn('project_id', $projectIds)->orderBy('path')->toBase()->get(['id', 'project_id', 'wbs_code', 'name']) as $p) {
            $packages[$s($p->project_id)][] = ['id' => $s($p->id), 'code' => $s($p->wbs_code), 'name' => $s($p->name)];
        }
        foreach (Contract::query()->whereIn('project_id', $projectIds)->orderBy('number')->toBase()->get(['id', 'project_id', 'number']) as $c) {
            $contracts[$s($c->project_id)][] = ['id' => $s($c->id), 'number' => $s($c->number)];
        }
        foreach (ProjectMember::query()->whereIn('project_id', $projectIds)->toBase()->get(['project_id', 'user_id']) as $m) {
            $members[$s($m->project_id)][$s($m->user_id)] = $s($m->user_id);
        }
        $result = [];
        foreach ($projectIds as $id) {
            $result[$id] = ['packages' => $packages[$id] ?? [], 'contracts' => $contracts[$id] ?? [], 'members' => array_values($members[$id] ?? [])];
        }

        return $result;
    }

    public function packageTree(string $workPackageId): array
    {
        $package = WorkPackage::query()->find($workPackageId);
        if ($package === null) {
            return [];
        }

        // The path holds the place of every package above (digits and "/" only), so the packages below start with it.
        return Lists::strings(WorkPackage::query()->where('project_id', $package->project_id)
            ->where(fn (Builder $q) => $q->whereKey($package->id)->orWhere('path', 'like', $package->path.'/%'))
            ->pluck('id'));
    }

    public function roundings(array $of): array
    {
        return app(Roundings::class)->counting($of);
    }

    public function lockForUpdate(string $projectId): void
    {
        Project::query()->whereKey($projectId)->lockForUpdate()->first(['id', 'tenant_id']);
    }

    /** @return Builder<WorkPackage> */
    private function open(string $userId, string $onDate): Builder
    {
        return $this->packages($this->joined($userId, $onDate)->select('id'));
    }

    /**
     * @param  list<mixed>|Builder<Project>  $projects
     * @return Builder<WorkPackage>
     */
    private function packages(array|Builder $projects): Builder
    {
        return WorkPackage::query()->where('status', 'open')->whereIn('project_id', $projects)->orderBy('project_id')->orderBy('path');
    }

    /**
     * The active projects the person is a member of on that day, or on one day of a time at least. Membership and
     * project must hold on one same day: three spans of days share one as soon as each two of them do.
     *
     * @return Builder<Project>
     */
    private function joined(string $userId, string $from, ?string $to = null): Builder
    {
        $to ??= $from;
        $members = ProjectMember::query()->where('user_id', $userId)
            ->where(fn (Builder $q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $to))
            ->where(fn (Builder $q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $from))
            ->whereColumn('project_members.project_id', 'projects.id')
            ->where(fn (Builder $q) => $q->whereNull('joined_on')->orWhereNull('projects.end_date')->orWhereColumn('joined_on', '<=', 'projects.end_date'))
            ->where(fn (Builder $q) => $q->whereNull('left_on')->orWhereNull('projects.start_date')->orWhereColumn('left_on', '>=', 'projects.start_date'));

        return Project::query()->where('status', 'active')->whereExists($members)
            ->where(fn (Builder $q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $to))
            ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from));
    }

    /**
     * @param  Collection<int, WorkPackage>  $packages
     * @return array<string, Bookable>
     */
    private function describe(Collection $packages): array
    {
        $projects = Project::query()->whereIn('id', $packages->pluck('project_id')->unique()->values())->get()->keyBy('id');
        $result = [];
        foreach ($packages as $package) {
            $project = $projects->get($package->project_id);
            $result[$package->id] = [
                'id' => $package->id, 'code' => $package->wbs_code, 'name' => $package->name, 'billable' => $package->billable,
                'project_id' => $package->project_id, 'project' => $project->name ?? '', 'company_id' => $project->company_id ?? '',
                // The service category key (ServiceCategories), if any.
                'category' => $package->service_category,
            ];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return array<string, array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}>
     */
    private function list(Collection $projects): array
    {
        $result = [];
        foreach ($projects as $p) {
            $result[$p->id] = ['id' => $p->id, 'name' => $p->name, 'number' => $p->number, 'company_id' => $p->company_id, 'currency' => $p->currency, 'billing_model' => $p->billing_model];
        }

        return $result;
    }
}
