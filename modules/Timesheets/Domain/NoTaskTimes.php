<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Models\User;
use Modules\Timesheets\Contracts\TaskTimes;

/** Without a module that has tasks. */
final class NoTaskTimes implements TaskTimes
{
    public function of(User $user, array $entryIds): ?array
    {
        return null;
    }

    public function within(string $entryId): int
    {
        return 0;
    }

    public function set(User $user, string $issueId, string $workPackageId, string $date, int $minutes, string|false|null $note, ?string $jobRoleId): ?string
    {
        abort(404);
    }

    public function find(User $user, string $text, array $workPackageIds): array
    {
        return [];
    }
}
