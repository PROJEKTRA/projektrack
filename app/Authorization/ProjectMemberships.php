<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;

/**
 * Contract the projects module implements (project_members). The core never
 * reads that module's tables; it asks through this interface.
 *
 * Implementations return project role ids of the current tenant only.
 */
interface ProjectMemberships
{
    /**
     * @return list<string> project role ids of $user in $projectId
     */
    public function projectRoleIds(User $user, string $projectId): array;

    /**
     * @return array<string, list<string>> project role ids of $user by project: one answer for a page over many projects
     */
    public function rolesByProject(User $user): array;

    /**
     * @return list<string> project role ids of $user across all projects
     */
    public function allProjectRoleIds(User $user): array;

    /**
     * @return list<string> projects $user is a member of today
     */
    public function projectIds(User $user): array;

    /**
     * @param  list<string>  $projectIds
     * @return list<string> active users who are members of one of the projects
     */
    public function membersOf(array $projectIds): array;

    /**
     * @param  list<string>  $projectRoleIds
     * @return list<string> users who hold one of the roles today, in the project or, with null, in any
     */
    public function holding(?string $projectId, array $projectRoleIds): array;

    /**
     * The places in projects that count today, without those somebody gave who may choose members only in that project,
     * such as its lead: nobody gets a say about a person by adding them (R28-20).
     *
     * @param  list<string>|null  $projectIds
     * @return list<array{project: string, user: string}>
     */
    public function entrusted(?string $userId = null, ?array $projectIds = null, ?string $projectRoleId = null): array;
}
