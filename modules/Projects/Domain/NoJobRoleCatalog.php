<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use Modules\Projects\Contracts\JobRoleCatalog;

/** Without the rates module there are no work roles. */
final class NoJobRoleCatalog implements JobRoleCatalog
{
    public function enabled(): bool
    {
        return false;
    }

    public function options(): array
    {
        return [];
    }

    public function names(array $ids): array
    {
        return [];
    }

    public function held(string $userId, string $projectId): array
    {
        return [];
    }

    public function holders(string $roleId, array $projectIds): array
    {
        return [];
    }

    public function hold(array $roleIds): array
    {
        return $roleIds;
    }
}
