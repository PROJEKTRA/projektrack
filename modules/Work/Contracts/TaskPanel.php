<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

use App\Models\User;

/** What another module shows on the page of a task (ADR-0012). It asks its own rights; the task itself was allowed already. */
interface TaskPanel
{
    /** @return array<string, mixed>|null null when there is nothing to show */
    public function of(string $issueId, User $user): ?array;
}
