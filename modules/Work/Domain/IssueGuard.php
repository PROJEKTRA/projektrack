<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Notifications\NoticeGuard;

/** The digest asks again whether a person may still open the task a notice is about. */
final class IssueGuard implements NoticeGuard
{
    public function __construct(private readonly Access $access) {}

    public function subject(): string
    {
        return 'issues';
    }

    public function mayOpen(User $user, string $subjectId): bool
    {
        return $this->access->visible(Issue::query(), $user)->whereKey($subjectId)->exists();
    }
}
