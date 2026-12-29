<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

/** A task was deleted; for a module that points at it. Told inside the transaction (S-2073). */
final readonly class TaskDeleted
{
    public function __construct(public string $issueId, public string $actorId) {}
}
