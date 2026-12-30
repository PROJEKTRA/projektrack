<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;

/**
 * Bound while the projects module is not installed: nobody has project roles.
 */
final class NoProjectMemberships implements ProjectMemberships
{
    public function projectRoleIds(User $user, string $projectId): array
    {
        return [];
    }

    public function rolesByProject(User $user): array
    {
        return [];
    }

    public function allProjectRoleIds(User $user): array
    {
        return [];
    }

    public function projectIds(User $user): array
    {
        return [];
    }

    public function membersOf(array $projectIds): array
    {
        return [];
    }

    public function membersBetween(array $projectIds, string $from, string $to): array
    {
        return [];
    }

    public function holding(?string $projectId, array $projectRoleIds): array
    {
        return [];
    }

    public function entrusted(?string $userId = null, ?array $projectIds = null, ?string $projectRoleId = null): array
    {
        return [];
    }
}
