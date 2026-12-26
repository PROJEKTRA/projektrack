<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Effective permissions of a user in the current tenant (S-0906).
 *
 * Deny by default: a permission counts only if
 * - a role of the user grants it (globally, or a project role in that project),
 * - it is registered by the core or an installed module,
 * - its module is enabled for the tenant, and
 * - the user's type may hold it (Light and Portal ceilings).
 *
 * Scoped per request or job; changes call flush().
 */
final class Permissions
{
    /** @var array<string, list<string>> */
    private array $roleIds = [];

    /** @var array<string, list<string>> */
    private array $global = [];

    /** @var array<string, list<string>> by the roles a user has in a project; most projects share them */
    private array $project = [];

    /** @var array<string, array<string, list<string>>> */
    private array $projectRoles = [];

    /** @var array<string, list<string>> what the roles in projects give, whichever project */
    private array $inAnyProject = [];

    /** Who looks at the program as somebody else in this request (S-1786), and as whom. */
    private ?User $viewer = null;

    private ?User $seenAs = null;

    private ?string $seenRole = null;

    public function __construct(
        private readonly PermissionCatalog $catalog,
        private readonly TenantModules $modules,
        private readonly ProjectMemberships $memberships,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * From now on the rights and projects of $viewer are those of the role or person, as far as the viewer
     * holds them too; null ends it. Who the viewer is, and what asks for a second factor, stays.
     */
    public function lookAs(User $viewer, Role|User|null $subject): void
    {
        $this->flush();
        $this->viewer = $subject === null ? null : $viewer;
        $this->seenRole = $subject instanceof Role ? $subject->id : null;
        // A role alone: somebody who has it and is in no project.
        $this->seenAs = $subject instanceof Role
            ? (new User)->forceFill(['id' => 'preview', 'tenant_id' => $viewer->tenant_id, 'user_type' => $subject->licensed_user_type])
            : $subject;
    }

    /** @return list<string> projects the user is a member of today; in a preview, those of the person looked as */
    public function projectIds(User $user): array
    {
        return $this->memberships->projectIds($this->seenBy($user) ?? $user);
    }

    /**
     * @return list<string> ids of the user's global roles
     */
    public function roleIdsOf(User $user): array
    {
        if ($this->seenRole !== null && $user === $this->seenAs) {
            return [$this->seenRole];
        }

        return $this->roleIds[$this->cacheKey($user)] ??= Lists::strings(DB::table('user_roles')
            ->where('tenant_id', $this->tenant->id())
            ->where('user_id', $user->id)
            ->orderBy('role_id')
            ->pluck('role_id'));
    }

    /** Holds the administrator role: may give any right, so nothing taken by mistake is lost. */
    public function isAdministrator(User $user): bool
    {
        return Role::query()->where('key', Role::ADMIN)->where('is_system', true)->whereIn('id', $this->roleIdsOf($user))->exists();
    }

    /**
     * Read for all projects at once: a board over all of them asks for each.
     *
     * @return list<string> ids of the user's roles in a project
     */
    public function projectRoleIdsOf(User $user, string $projectId): array
    {
        $user = $this->seenBy($user) ?? $user;

        return $this->rolesIn($user, $projectId);
    }

    /** @return list<string> */
    private function rolesIn(User $user, string $projectId): array
    {
        return ($this->projectRoles[$this->cacheKey($user)] ??= $this->memberships->rolesByProject($user))[strtolower($projectId)] ?? [];
    }

    /**
     * Permissions the user holds everywhere in the tenant.
     *
     * @return list<string>
     */
    public function of(User $user): array
    {
        return $this->seen($user, $this->everywhere(...));
    }

    /** @return list<string> */
    private function everywhere(User $user): array
    {
        return $this->global[$this->cacheKey($user)] ??= $this->effective($user, $this->grantedTo($this->roleIdsOf($user), 'role_permissions', 'role_id'));
    }

    /**
     * What the user's global roles (and the roles in one project) give, also of a module that is switched
     * off now: the rights the user has again when it comes back. Only to compare, never to allow something.
     *
     * @return list<string>
     */
    public function ofRoles(User $user, ?string $projectId = null): array
    {
        return array_values(array_filter([
            ...$this->grantedTo($this->roleIdsOf($user), 'role_permissions', 'role_id'),
            ...($projectId === null ? [] : $this->grantedTo($this->memberships->projectRoleIds($user, $projectId), 'project_role_permissions', 'project_role_id')),
        ], $user->user_type->allows(...)));
    }

    /**
     * Permissions the user holds inside one project: global ones plus those of
     * the user's project roles there.
     *
     * @return list<string>
     */
    public function inProject(User $user, string $projectId): array
    {
        return $this->seen($user, fn (User $who): array => $this->within($who, $projectId));
    }

    /** @return list<string> */
    private function within(User $user, string $projectId): array
    {
        $roleIds = $this->rolesIn($user, $projectId);

        return $this->project[$this->cacheKey($user).'|'.implode(',', $roleIds)] ??= array_values(array_unique([
            ...$this->everywhere($user),
            ...$this->effective($user, $this->grantedTo($roleIds, 'project_role_permissions', 'project_role_id')),
        ]));
    }

    /**
     * Permissions the user holds everywhere or in at least one project.
     *
     * @return list<string>
     */
    public function anywhere(User $user): array
    {
        return $this->seen($user, fn (User $who): array => array_values(array_unique([
            ...$this->everywhere($who),
            ...$this->inAnyProject[$this->cacheKey($who)] ??= $this->effective($who, $this->grantedTo($this->memberships->allProjectRoleIds($who), 'project_role_permissions', 'project_role_id')),
        ])));
    }

    public function allows(User $user, string $permission, ?string $projectId = null): bool
    {
        if ($user->tenant_id !== $this->tenant->id()) {
            return false;
        }

        $held = $projectId === null ? $this->of($user) : $this->inProject($user, $projectId);

        return in_array($permission, $held, true);
    }

    /**
     * Those of the people who hold a permission in a project: the answer of allows() for many at once.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function holders(string $permission, string $projectId, array $userIds): array
    {
        $module = $this->catalog->moduleOf($permission);
        if ($module === null || ! $this->modules->isEnabled($module)) {
            return [];
        }
        $giving = fn (string $table, string $column): array => Lists::strings(DB::table($table)->where('tenant_id', $this->tenant->id())->where('permission_key', $permission)->pluck($column));
        $ids = [
            ...Lists::strings(DB::table('user_roles')->where('tenant_id', $this->tenant->id())->whereIn('user_id', $userIds)->whereIn('role_id', $giving('role_permissions', 'role_id'))->pluck('user_id')),
            ...$this->memberships->holding($projectId, $giving('project_role_permissions', 'project_role_id')),
        ];

        return Lists::strings(User::query()->whereIn('id', array_intersect($userIds, $ids))->get()->filter(fn (User $u): bool => $u->user_type->allows($permission))->pluck('id'));
    }

    /**
     * Everything granted to the user, before ceilings and module state. Used to
     * derive the user type (ADR-0003), which must see what roles would give.
     *
     * @return list<string>
     */
    public function rawGrants(User $user): array
    {
        $keys = [
            ...$this->grantedTo($this->roleIdsOf($user), 'role_permissions', 'role_id'),
            ...$this->grantedTo($this->memberships->allProjectRoleIds($user), 'project_role_permissions', 'project_role_id'),
        ];

        return array_values(array_unique(array_filter($keys, fn (string $key): bool => $this->catalog->has($key))));
    }

    public function flush(): void
    {
        $this->roleIds = [];
        $this->global = [];
        $this->project = [];
        $this->projectRoles = [];
        $this->inAnyProject = [];
    }

    /** Whether the user looks as a role or person now (S-1786). */
    public function looksAs(User $user): bool
    {
        return $this->seenBy($user) !== null;
    }

    /** Whom the user looks as; null when nobody, which is nearly always. */
    private function seenBy(User $user): ?User
    {
        return $this->viewer !== null && $user->id === $this->viewer->id ? $this->seenAs : null;
    }

    /**
     * What the user holds; in a preview only what the one looked as holds too.
     *
     * @param  Closure(User): list<string>  $rights
     * @return list<string>
     */
    private function seen(User $user, Closure $rights): array
    {
        $as = $this->seenBy($user);

        return $as === null ? $rights($user) : array_values(array_intersect($rights($as), $rights($user)));
    }

    private function cacheKey(User $user): string
    {
        return $this->tenant->id().'|'.$user->id;
    }

    /**
     * @param  list<string>  $roleIds
     * @return list<string>
     */
    private function grantedTo(array $roleIds, string $table, string $column): array
    {
        if ($roleIds === []) {
            return [];
        }

        return Lists::strings(DB::table($table)
            ->where('tenant_id', $this->tenant->id())
            ->whereIn($column, $roleIds)
            ->distinct()
            ->orderBy('permission_key')
            ->pluck('permission_key'));
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function effective(User $user, array $keys): array
    {
        $type = $user->user_type;

        return array_values(array_filter($keys, function (string $key) use ($type): bool {
            $module = $this->catalog->moduleOf($key);

            return $module !== null && $this->modules->isEnabled($module) && $type->allows($key);
        }));
    }
}
