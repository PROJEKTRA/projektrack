<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Authorization\Permissions;
use App\Authorization\ProjectMemberships;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * Who sees and does what with tasks. A task somebody may not see looks like
 * one that does not exist.
 *
 * @phpstan-type Project array{id: string, name: string, number: string, company_id: string, currency: string, billing_model: string}
 */
final class Access
{
    /** @var array<string, list<string>|null> by user and permission; null is every project */
    private array $projects = [];

    public function __construct(private readonly Permissions $permissions, private readonly ProjectMemberships $memberships, private readonly ProjectDirectory $directory) {}

    /** @return list<string>|null null for every project */
    public function projectIds(User $user, string $permission = 'work.view'): ?array
    {
        $key = "{$user->tenant_id}|{$user->id}|{$permission}";
        if (! array_key_exists($key, $this->projects)) {
            $this->projects[$key] = $this->permissions->allows($user, $permission) ? null
                : array_values(array_filter($this->permissions->projectIds($user), fn (string $id): bool => $this->permissions->allows($user, $permission, $id)));
        }

        return $this->projects[$key];
    }

    /** @return list<Project> active ones by name */
    public function projects(User $user, string $permission = 'work.view'): array
    {
        $ids = $this->projectIds($user, $permission);

        return array_values(array_filter($this->directory->active(), fn (array $p): bool => $ids === null || in_array($p['id'], $ids, true)));
    }

    /**
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public function visible(Builder $query, User $user): Builder
    {
        $ids = $this->projectIds($user);

        return $ids === null ? $query : $query->whereIn('project_id', $ids);
    }

    /** @return Project */
    public function project(string $id, User $user, string $permission = 'work.view'): array
    {
        $project = $this->directory->projects([$id])[$id] ?? null;
        abort_if($project === null || ! $this->permissions->allows($user, 'work.view', $id), 404);
        abort_unless($this->permissions->allows($user, $permission, $id), 403);

        return $project;
    }

    /** @return array{id: string, name: string, manage: bool} a project as its pages head it */
    public function heading(string $id, User $user, string $permission = 'work.view'): array
    {
        $project = $this->project($id, $user, $permission);

        return ['id' => $project['id'], 'name' => $project['name'], 'manage' => $this->permissions->allows($user, 'work.boards.manage', $id)];
    }

    public function issue(string $id, User $user, string $permission = 'work.view'): Issue
    {
        $issue = Issue::query()->find($id);
        abort_if($issue === null || ! $this->permissions->allows($user, 'work.view', $issue->project_id), 404);
        abort_unless($this->permissions->allows($user, $permission, $issue->project_id), 403);

        return $issue;
    }

    /** A deleted task of a project in which the person may delete some. */
    public function deleted(string $id, User $user): Issue
    {
        $issue = Issue::query()->onlyTrashed()->find($id);
        abort_if($issue === null || ! $this->permissions->allows($user, 'work.view', $issue->project_id), 404);
        abort_unless($this->permissions->allows($user, 'work.delete', $issue->project_id), 403);

        return $issue;
    }

    public function may(User $user, string $permission, string $projectId): bool
    {
        return $this->permissions->allows($user, $permission, $projectId);
    }

    /** Who manages the project may take every transition. */
    public function leads(User $user, string $projectId): bool
    {
        return $this->permissions->allows($user, 'projects.manage', $projectId);
    }

    /** @return list<string> ids of the roles a person has in a project */
    public function roles(User $user, string $projectId): array
    {
        return $this->permissions->projectRoleIdsOf($user, $projectId);
    }

    /**
     * @param  list<string>  $roleIds
     * @return list<string> people with one of the roles in the project
     */
    public function holding(string $projectId, array $roleIds): array
    {
        return $roleIds === [] ? [] : $this->memberships->holding($projectId, $roleIds);
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string> those of them who may see the tasks of the project
     */
    public function seeing(string $projectId, array $userIds): array
    {
        return $this->permissions->holders('work.view', $projectId, $userIds);
    }

    /** @return array<string, string> id => name of the people a task of the project can be given to */
    public function people(string $projectId): array
    {
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', $this->memberships->membersOf([$projectId]))->orderBy('name')->pluck('name', 'id')->all();

        return $names;
    }
}
