<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Support\Lists;
use Modules\Rates\Contracts\JobRoleUse;

/** The work packages assigned to a work role (S-1746): an assignment, never history. Hours planned for it in a contract keep the role (S-1841). */
final class RoleAssignments implements JobRoleUse
{
    public function history(array $roleIds, array $held, array $inProjects = []): array
    {
        $counts = [];
        foreach (ContractRoleQuota::query()->whereIn('job_role_id', $roleIds)->get(['job_role_id']) as $row) {
            $counts[$row->job_role_id]['contract_quotas'] = ($counts[$row->job_role_id]['contract_quotas'] ?? 0) + 1;
        }

        return $counts;
    }

    public function assignments(array $roleIds): array
    {
        $counts = [];
        foreach (WorkPackageRole::query()->whereIn('job_role_id', $roleIds)->get(['job_role_id']) as $row) {
            $counts[$row->job_role_id]['work_packages'] = ($counts[$row->job_role_id]['work_packages'] ?? 0) + 1;
        }

        return $counts;
    }

    public function release(string $roleId): array
    {
        $of = WorkPackageRole::query()->where('job_role_id', $roleId);
        $packages = Lists::strings((clone $of)->lockForUpdate()->pluck('work_package_id'));
        $of->delete();

        return ['work_packages' => $packages];
    }
}
