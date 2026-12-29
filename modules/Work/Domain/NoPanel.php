<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use Modules\Work\Contracts\TaskPanel;

/** Nothing beside the task, while no module adds something. */
final class NoPanel implements TaskPanel
{
    public function of(string $issueId, User $user): ?array
    {
        return null;
    }
}
