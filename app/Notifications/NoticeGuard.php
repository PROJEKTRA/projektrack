<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Notifications;

use App\Models\User;

/**
 * A module that knows who may open what: the daily digest asks it again before
 * a notice about its subject is mailed, as the notice may be hours old and the
 * person may have lost the right in the meantime.
 */
interface NoticeGuard
{
    public const string TAG = 'notice.guards';

    /** The subject type of the notices this guard answers for. */
    public function subject(): string;

    /** Whether the person may still open the subject now. */
    public function mayOpen(User $user, string $subjectId): bool;
}
