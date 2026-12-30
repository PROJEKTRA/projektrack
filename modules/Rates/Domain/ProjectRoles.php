<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Modules\TenantModules;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Timesheets\Contracts\BookingRoles;

final class ProjectRoles implements BookingRoles, JobRoleCatalog
{
    public function __construct(private readonly TenantModules $modules, private readonly TenantContext $tenant) {}

    public function of(string $userId, string $projectId): array
    {
        return $this->ofAll($userId, [$projectId])[$projectId] ?? [];
    }

    public function ofAll(string $userId, array $projectIds): array
    {
        // Switched off, nobody has a job to choose; what time was booked in keeps its name.
        if ($projectIds === [] || ! $this->modules->isEnabled('rates')) {
            return [];
        }

        // The job given first is the one taken where none is said.
        $rows = ProjectJobRole::query()->whereIn('project_id', $projectIds)->where('user_id', $userId)->whereNull('removed_at')->orderBy('id')->get(['project_id', 'job_role_id']);
        $names = $this->names(Lists::strings($rows->pluck('job_role_id')));
        $roles = [];
        foreach ($rows as $row) {
            $roles[$row->project_id][] = ['id' => $row->job_role_id, 'name' => $names[$row->job_role_id] ?? ''];
        }

        return $roles;
    }

    public function enabled(): bool
    {
        return $this->modules->isEnabled('rates');
    }

    public function heldOn(string $userId, string $projectId, string $date): array
    {
        // Time of that day is priced by the job of that day, also while the module is switched off.
        $from = CarbonImmutable::parse($date, $this->tenant->current()->timezone)->utc();

        return Lists::strings(ProjectJobRole::query()->where('project_id', $projectId)->where('user_id', $userId)
            ->where(fn (Builder $q) => $q->whereNull('removed_at')->orWhere('removed_at', '>=', $from))->orderBy('id')->pluck('job_role_id'));
    }

    public function options(): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $out = [];
        foreach (JobRole::query()->whereNull('retired_at')->orderBy('name')->limit(500)->get(['id', 'tenant_id', 'name']) as $role) {
            $out[] = ['id' => $role->id, 'name' => $role->name];
        }

        return $out;
    }

    public function held(string $userId, string $projectId): array
    {
        return array_column($this->of($userId, $projectId), 'id');
    }

    public function holders(string $roleId, array $projectIds): array
    {
        return $this->enabled() ? Lists::strings(ProjectJobRole::query()->whereIn('project_id', $projectIds)->where('job_role_id', $roleId)->whereNull('removed_at')->distinct()->pluck('user_id')) : [];
    }

    public function hold(array $roleIds): array
    {
        return JobRole::hold($roleIds);
    }

    public function first(string $userId, string $projectId): ?string
    {
        return Lists::strings(ProjectJobRole::query()->where('project_id', $projectId)->where('user_id', $userId)->orderBy('id')->limit(1)->pluck('job_role_id'))[0] ?? null;
    }

    public function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach (JobRole::query()->whereIn('id', $ids)->get(['id', 'tenant_id', 'name']) as $role) {
            $names[$role->id] = $role->name;
        }

        return $names;
    }
}
