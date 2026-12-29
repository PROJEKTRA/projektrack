<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Facades\DB;

/**
 * Who somebody may act on (S-0931, SEC-31): never the own account and nobody holding a role with a
 * permission the actor does not hold. Shared by
 * Admin > Users and the API, so both refuse the same people.
 */
final readonly class ChangeableUsers
{
    public function __construct(private Permissions $permissions) {}

    /** The user of the current tenant; 404 when unknown, 403 when out of reach. */
    public function find(User $actor, string $id): User
    {
        $person = User::query()->findOrFail($id);
        // Nobody comes back from being anonymous (S-1766), and a technical account is changed by no one (S-1990).
        abort_if($person->id === $actor->id || $person->anonymized_at !== null || $person->user_type === UserType::Service, 403);
        // The administrator role reaches everybody: it can lack a right of a module that is gone (S-1785).
        if ($this->permissions->isAdministrator($actor)) {
            return $person;
        }
        $held = Role::query()->whereIn('id', $this->permissions->roleIdsOf($person))->get();
        abort_if($held->contains(fn (Role $r): bool => ! $this->mayHandOut($actor, $r)), 403);
        abort_if(! $this->covers($actor, $person), 403);

        return $person;
    }

    /** The actor holds everything the person was given, roles in projects and modules that are switched off included. */
    public function covers(User $actor, User $person): bool
    {
        return array_diff($this->permissions->rawGrants($person), $this->permissions->ofRoles($actor)) === [];
    }

    /** The actor holds every permission of the role; one of a module that is switched off counts by the own roles. */
    public function mayHandOut(User $actor, Role $role): bool
    {
        return $this->handOut($actor, [$role->id]) !== [];
    }

    /**
     * Those of the roles the actor may hand out, asked once for all of them.
     *
     * @param  list<string>  $roleIds  of roles of the company; an unknown one is not refused here
     * @return list<string>
     */
    public function handOut(User $actor, array $roleIds): array
    {
        $beyond = Lists::strings(DB::table('role_permissions')->where('tenant_id', $actor->tenant_id)->whereIn('role_id', $roleIds)
            ->whereNotIn('permission_key', $this->permissions->ofRoles($actor))->distinct()->pluck('role_id'));

        return array_values(array_diff($roleIds, $beyond));
    }
}
