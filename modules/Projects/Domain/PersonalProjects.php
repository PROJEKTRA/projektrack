<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\ProjectRole;
use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Support\Lists;

/** Projects and work packages a person belonged to (S-1765, S-1766). They stay without the name. */
final class PersonalProjects implements PersonalRecords
{
    public function area(): string
    {
        return 'projects';
    }

    public function export(User $person): array
    {
        $members = ProjectMember::query()->where('user_id', $person->id)->orderBy('id')->get();
        $projects = Project::query()->whereIn('id', Lists::strings($members->pluck('project_id')))->get()->keyBy('id');
        $roles = ProjectRole::query()->get()->mapWithKeys(fn (ProjectRole $r): array => [$r->id => $r->name_string !== null ? __($r->name_string) : $r->key]);
        $packages = WorkPackage::query()->whereIn('id', WorkPackageAssignee::query()->where('user_id', $person->id)->select('work_package_id'))->orderBy('id')->get();

        return [
            'projects' => array_values($members->map(fn (ProjectMember $m): array => ['project' => ($p = $projects->get($m->project_id)) === null ? null : "{$p->number} {$p->name}", 'role' => $roles->get($m->project_role_id), 'from' => $m->joined_on?->toDateString(), 'to' => $m->left_on?->toDateString()])->all()),
            'work_packages' => array_values($packages->map(fn (WorkPackage $p): array => ['work_package' => "{$p->wbs_code} {$p->name}"])->all()),
        ];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void {}
}
