<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * @phpstan-import-type Bookable from ProjectDirectory
 */
final class Directory implements ProjectDirectory
{
    public function bookable(string $userId, string $onDate): array
    {
        return array_values($this->describe($this->open($userId, $onDate)->get()));
    }

    public function mayBook(string $userId, string $workPackageId, string $onDate): bool
    {
        return $this->open($userId, $onDate)->whereKey($workPackageId)->exists();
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

        return $c === null ? null : ['id' => $c->id, 'number' => $c->number, 'project_id' => $c->project_id];
    }

    public function rounding(string $workPackageId): array
    {
        $contractId = WorkPackage::query()->findOrFail($workPackageId)->contract_id;
        $contract = $contractId === null ? null : Contract::query()->find($contractId);

        return ['rounding' => $contract->rounding_minutes ?? 1, 'minimum' => $contract->minimum_minutes ?? 0];
    }

    public function lockForUpdate(string $projectId): void
    {
        Project::query()->whereKey($projectId)->lockForUpdate()->first(['id', 'tenant_id']);
    }

    /** @return Builder<WorkPackage> */
    private function open(string $userId, string $onDate): Builder
    {
        $members = ProjectMember::query()->where('user_id', $userId)
            ->where(fn (Builder $q) => $q->whereNull('joined_on')->orWhereDate('joined_on', '<=', $onDate))
            ->where(fn (Builder $q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $onDate));
        $projects = Project::query()->where('status', 'active')
            ->where(fn (Builder $q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $onDate))
            ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $onDate));

        return WorkPackage::query()->where('status', 'open')
            ->whereIn('project_id', $members->select('project_id'))
            ->whereIn('project_id', $projects->select('id'))
            ->orderBy('project_id')->orderBy('path');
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
                // The service category key (WorkPackage::CATEGORIES), if any.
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
