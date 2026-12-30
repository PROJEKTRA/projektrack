<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Support\Lists;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\WorkPackage;

/** In which projects a person sees the plan or may change it. What is out of reach is not there: 404 (S-1926). */
final readonly class Reach
{
    public function __construct(private Permissions $permissions, private Projects $projects) {}

    /** Whether the right holds for the whole company. */
    public function everywhere(User $user): bool
    {
        return $this->permissions->allows($user, 'planning.view') && $this->permissions->allows($user, 'projects.view');
    }

    /** @return list<string> ids of the projects whose plan the person sees */
    public function projects(User $user): array
    {
        $ids = Lists::strings($this->projects->visibleTo($user)->orderBy('name')->orderBy('id')->pluck('id'));

        return $this->permissions->allows($user, 'planning.view') ? $ids : array_values(array_filter($ids, fn (string $id): bool => $this->permissions->allows($user, 'planning.view', $id)));
    }

    /** @param 'planning.view'|'planning.plan' $right */
    public function project(User $user, string $id, string $right = 'planning.view'): Project
    {
        $project = $this->projects->visibleTo($user)->findOrFail(strtolower($id));
        abort_unless($this->permissions->allows($user, 'planning.view', $project->id) && $this->permissions->allows($user, $right, $project->id), 404);

        return $project;
    }

    /** A work package in a project where the person may plan. */
    public function package(User $user, string $id): WorkPackage
    {
        $package = WorkPackage::query()->findOrFail(strtolower($id));
        $this->project($user, $package->project_id, 'planning.plan');

        return $package;
    }

    /** An allocation in a project where the person may plan. */
    public function allocation(User $user, string $id): Allocation
    {
        $allocation = Allocation::query()->findOrFail(strtolower($id));
        $this->project($user, $allocation->project_id, 'planning.plan');

        return $allocation;
    }
}
