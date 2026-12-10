<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Contracts;

use App\Models\User;

/**
 * Where a project came from, for example a quote (S-0997).
 */
interface ProjectOrigin
{
    /** @return array{label: string, href: string}|null nothing when there is none or the user may not see it */
    public function of(string $projectId, User $viewer): ?array;
}
