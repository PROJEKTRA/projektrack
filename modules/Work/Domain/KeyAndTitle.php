<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use Modules\Work\Contracts\TimeLabels;

/** Time on a task stands under its key, while no module knows it by another name. */
final class KeyAndTitle implements TimeLabels
{
    public function of(string $issueId): ?array
    {
        return null;
    }

    public function hint(string $issueId): ?string
    {
        return null;
    }
}
