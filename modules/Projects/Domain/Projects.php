<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\CustomerHold;

final class Projects
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Permissions $permissions,
        private readonly AuditLog $audit,
        private readonly RoleManager $roles,
        private readonly ProjectFields $fields,
        private readonly KickoffList $kickoff,
    ) {}

    /** @return Builder<Project> projects the user may open */
    public function visibleTo(User $user): Builder
    {
        $query = Project::query();
        if ($this->permissions->allows($user, 'projects.view')) {
            return $query;
        }

        return $query->whereIn('id', array_filter($this->permissions->projectIds($user), fn (string $id): bool => $this->permissions->allows($user, 'projects.view', $id)));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string|null>  $custom  own fields, as ProjectFields::read() returns them
     * @param  list<string>  $kickoff  points of the list of its start; without any the usual ones
     * @param  bool  $sample  an invented one starts no rule
     */
    public function create(array $values, User $actor, string $leadRoleId, array $custom = [], ?array $kickoff = null, bool $sample = false): Project
    {
        return DB::transaction(function () use ($values, $actor, $leadRoleId, $custom, $kickoff, $sample): Project {
            Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $last = Project::query()->orderByDesc('number')->first()->number ?? 'P-0';
            $project = Project::query()->create([...$values, 'number' => sprintf('P-%05d', (int) substr($last, 2) + 1), 'status' => 'active']);
            // Whoever starts a project leads it.
            ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $actor->id, 'project_role_id' => $leadRoleId]);
            $this->permissions->flush();
            $this->roles->refreshUserType($actor);
            $this->audit->record('projects.project.created', $project, ['number' => $project->number], $actor);
            $this->fields->put($project, $custom, $actor);
            $this->kickoff->begin($project, $kickoff);
            if (! $sample) {
                app(ProjectAutomation::class)->raise('created', $project, $actor->id);
            }

            return $project;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string|null>  $custom  own fields, as ProjectFields::read() returns them
     * @param  (callable(Project): void)|null  $recheck  asks once more, with the project locked, whether another currency is allowed
     */
    public function update(Project $project, array $values, User $actor, array $custom = [], ?callable $recheck = null): void
    {
        $project->fill($values);
        $fields = array_keys($project->getDirty());
        if ($fields === [] && $custom === []) {
            return;
        }
        if (in_array('company_id', $fields, true)) {
            foreach (app()->tagged(CustomerHold::TAG) as $hold) {
                /** @var CustomerHold $hold */
                $why = $hold->against($project->id, $project->company_id);
                if ($why !== null) {
                    throw ValidationException::withMessages(['company_id' => $why]);
                }
            }
        }
        DB::transaction(function () use ($project, $fields, $custom, $actor, $recheck): void {
            if ($recheck !== null && in_array('currency', $fields, true)) {
                // An amount entered meanwhile holds the old currency.
                $recheck(Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail());
            }
            if ($fields !== []) {
                $project->save();
                $this->audit->record('projects.project.updated', $project, ['fields' => $fields], $actor);
            }
            $this->fields->put($project, $custom, $actor);
            if (in_array('status', $fields, true)) {
                app(ProjectAutomation::class)->raise(match ($project->status) {
                    'on_hold' => 'held', 'closed' => 'closed', default => 'resumed'
                }, $project, $actor->id);
            }
        });
    }
}
