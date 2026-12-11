<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Models\User;
use Modules\Projects\Contracts\ProjectOrigin;

/** Until a module that makes projects is installed. */
final class NoOrigin implements ProjectOrigin
{
    public function of(string $projectId, User $viewer): ?array
    {
        return null;
    }
}
