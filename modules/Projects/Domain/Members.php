<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Models\ProjectRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** People in projects with their roles there; an invitation can bring them along (S-1789). */
final class Members
{
    private const string RIGHT = 'projects.members.manage';

    public function __construct(private readonly Permissions $permissions, private readonly RoleManager $roles, private readonly AuditLog $audit) {}

    /** Nobody hands out or takes away more than they hold themselves in this project. */
    public function mayGive(User $actor, string $projectId, ProjectRole $role): bool
    {
        return array_diff($role->permissionKeys(), $this->permissions->ofRoles($actor, $projectId)) === [];
    }

    /** Adds a person somebody chose, with everything that can stand against it; the refusal belongs to that field. */
    public function join(Project $project, string $personId, string $roleId, User $actor, string $field = 'user_id'): void
    {
        // An account of rules is nobody: it gets its roles where it is made (S-2006).
        $person = User::query()->where('user_type', '!=', UserType::Service)->findOrFail($personId);
        $role = ProjectRole::query()->findOrFail($roleId);
        if (! $this->mayGive($actor, $project->id, $role)) {
            // One of several places of a template: say which.
            throw_if($field !== 'user_id', ValidationException::withMessages([$field => __('projects:errors.member_role', ['role' => $role->label()])]));
            abort(403);
        }
        // The lists offer none of these: the project belongs to the company, not to an account of a customer.
        if (in_array($person->user_type, [UserType::Portal, UserType::Service], true)) {
            throw ValidationException::withMessages([$field => __('projects:errors.member_customer')]);
        }
        // A leaver joins no project (BL-071).
        if ($person->deactivated_at !== null) {
            throw ValidationException::withMessages([$field => __('projects:errors.member_inactive')]);
        }
        $there = ProjectMember::query()->where('project_id', $project->id)->where('user_id', $person->id)->where('project_role_id', $role->id)->first();
        // Somebody with the right for the whole company adds the person once more: now the place counts for everything (R28-20).
        if ($there !== null && ! ($there->added_in_project && $this->permissions->allows($actor, self::RIGHT))) {
            throw ValidationException::withMessages([$field => __('projects:errors.member_exists')]);
        }
        $this->add($project, $person, $role, $actor);
    }

    public function add(Project $project, User $person, ProjectRole $role, User $actor): void
    {
        DB::transaction(function () use ($project, $person, $role, $actor): void {
            $member = ProjectMember::query()->updateOrCreate(['project_id' => $project->id, 'user_id' => $person->id, 'project_role_id' => $role->id], ['added_in_project' => ! $this->permissions->allows($actor, self::RIGHT)]);
            $this->audit->record('projects.member.added', $member, ['project' => $project->number, 'user' => $person->id, 'role' => $role->key, 'added_in_project' => $member->added_in_project], $actor);
            $this->permissions->flush();
            // Project roles count for the user type (ADR-0003): in the same transaction (BL-033).
            $this->roles->refreshUserType($person);
        });
    }

    /**
     * The projects an invitation can name: those in which the actor manages members, with the roles they may give there.
     *
     * @return array{label: string, option: string, add: string, items: list<array{value: string, text: string, options: list<array{value: string, text: string}>}>}|null
     */
    public function offer(User $actor): ?array
    {
        $projects = Project::query()->where('status', '!=', 'closed')->orderBy('name')->orderBy('id');
        if (! $this->permissions->allows($actor, 'projects.members.manage')) {
            $projects->whereIn('id', array_filter($this->permissions->projectIds($actor), fn (string $id): bool => $this->permissions->allows($actor, 'projects.members.manage', $id)));
        }
        $roles = ProjectRole::query()->orderBy('id')->get();
        $needs = $roles->mapWithKeys(fn (ProjectRole $r): array => [$r->id => $r->permissionKeys()])->all();
        $everywhere = $this->permissions->ofRoles($actor);
        $all = array_diff(array_merge(...array_values($needs)), $everywhere) === [];
        $items = [];
        foreach ($projects->get() as $project) {
            $held = $all ? $everywhere : $this->permissions->ofRoles($actor, $project->id);
            $options = array_values($roles->filter(fn (ProjectRole $r): bool => array_diff($needs[$r->id], $held) === [])->map(fn (ProjectRole $r): array => ['value' => $r->id, 'text' => $r->label()])->all());
            if ($options !== []) {
                $items[] = ['value' => $project->id, 'text' => "{$project->number} {$project->name}", 'options' => $options];
            }
        }

        return $items === [] ? null : ['label' => 'projects:invitation.label', 'option' => 'projects:invitation.role', 'add' => 'projects:invitation.add', 'items' => $items];
    }

    /**
     * The projects chosen in an invitation. One that is refused refuses all of it.
     *
     * @param  mixed  $chosen  list of project ("id") and role ("role")
     * @return array{0: string, 1: array<string, string>} the line for the mail
     */
    public function invite(User $actor, User $person, mixed $chosen): array
    {
        /** @var array{projects: list<array{id: string, role: string}>} $data */
        $data = Validator::make(['projects' => $chosen], [
            'projects' => ['list', 'max:50'],
            'projects.*.id' => ['required', 'ulid', 'distinct:ignore_case'],
            'projects.*.role' => ['required', 'ulid'],
        ])->validate();
        $names = [];
        foreach ($data['projects'] as ['id' => $id, 'role' => $roleId]) {
            $project = Project::query()->where('status', '!=', 'closed')->find(strtolower($id));
            // A project the actor does not manage members in reads like one that does not exist.
            if ($project === null || ! $this->permissions->allows($actor, 'projects.members.manage', $project->id)) {
                throw ValidationException::withMessages(['projects' => __('projects:errors.invitation_project')]);
            }
            $role = ProjectRole::query()->findOrFail(strtolower($roleId));
            abort_unless($this->mayGive($actor, $project->id, $role), 403);
            $this->add($project, $person, $role, $actor);
            $names[] = $project->name;
        }

        return ['projects:invitation.mail', ['projects' => implode(', ', $names)]];
    }
}
