<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Contracts;

/**
 * What another module holds of work roles (S-1746). Each module that stores a role tags its answer
 * with TAG, so no module reads the tables of another. Answers cover the current tenant only, also
 * while the module is switched off: its records still name the role.
 */
interface JobRoleUse
{
    public const string TAG = 'rates.job_role_use';

    /**
     * Records that name a role and stay as they are: a role with any of them is never deleted.
     *
     * @param  list<string>  $roleIds
     * @param  array<string, list<array{user_id: string, from: string, to: string|null}>>  $held  who held each role from when to when
     * @param  array<string, list<array{user_id: string, project_id: string}>>  $inProjects  in which projects each role was ever given
     * @return array<string, array<string, int>> role id => kind => how many; nothing for a role without
     */
    public function history(array $roleIds, array $held, array $inProjects = []): array;

    /**
     * Assignments that are removed with a role.
     *
     * @param  list<string>  $roleIds
     * @return array<string, array<string, int>> role id => kind => how many
     */
    public function assignments(array $roleIds): array;

    /**
     * Removes the assignments of one role, inside the transaction that deletes it.
     *
     * @return array<string, list<string>> kind => ids of what lost the role
     */
    public function release(string $roleId): array;
}
