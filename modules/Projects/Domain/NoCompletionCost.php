<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Modules\Projects\Contracts\CompletionCost;

/** Without the module that counts it. */
final class NoCompletionCost implements CompletionCost
{
    public function available(): bool
    {
        return false;
    }

    public function seenBy(User $user, ?Project $project): bool
    {
        return false;
    }

    public function of(array $projectIds): array
    {
        return [];
    }
}
