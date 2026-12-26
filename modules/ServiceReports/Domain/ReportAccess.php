<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may do what with a report. One over several projects needs the right in
 * every project it holds (S-1827).
 */
final readonly class ReportAccess
{
    public function __construct(private Permissions $permissions) {}

    public function allows(User $user, string $permission, ServiceReport $report): bool
    {
        $projects = $report->projectIds();

        return $projects !== [] && array_all($projects, fn (string $id): bool => $this->permissions->allows($user, $permission, $id));
    }

    /** Whether the user sees the report at all; one with amounts needs the right to amounts as well. */
    public function sees(User $user, ServiceReport $report): bool
    {
        return $this->allows($user, 'service_reports.view', $report) && (! $report->with_amounts || $this->allows($user, 'service_reports.view_amounts', $report));
    }

    /**
     * Only the reports the user sees and holds the further permission for, in the database, so that a limit counts none of the others.
     *
     * @param  Builder<ServiceReport>  $query
     * @return Builder<ServiceReport>
     */
    public function visible(Builder $query, User $user, ?string $permission = null): Builder
    {
        $projects = ServiceReport::query()->whereNotNull('project_id')->distinct()->pluck('project_id')
            ->filter(fn (mixed $id): bool => is_string($id) && $this->permissions->allows($user, 'service_reports.view', $id) && ($permission === null || $this->permissions->allows($user, $permission, $id)))->values();
        $amounts = $projects->filter(fn (string $id): bool => $this->permissions->allows($user, 'service_reports.view_amounts', $id))->values();
        $wide = ServiceReport::query()->whereNull('project_id')->get(['id', 'tenant_id', 'project_id', 'project_ids', 'with_amounts'])
            ->filter(fn (ServiceReport $r): bool => $this->sees($user, $r) && ($permission === null || $this->allows($user, $permission, $r)))->map(fn (ServiceReport $r): string => $r->id)->values();

        return $query->where(fn (Builder $q) => $q->whereIn('id', $wide->all())
            ->orWhere(fn (Builder $q) => $q->whereIn('project_id', $projects->all())->where(fn (Builder $q) => $q->where('with_amounts', false)->orWhereIn('project_id', $amounts->all()))));
    }
}
