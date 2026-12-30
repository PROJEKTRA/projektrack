<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\WayApprovals;

/** Without a module that asks for approvals the way stays closed. */
final class NoWayApprovals implements WayApprovals
{
    public function offered(): bool
    {
        return false;
    }

    public function ask(array $way, User $by): void
    {
        throw ValidationException::withMessages(['transition' => __('work:errors.approval_off')]);
    }
}
