<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Contracts;

/** A task was deleted, or brought back. Told inside the transaction, so that both hold or none. */
final readonly class TaskGone
{
    public function __construct(public string $id, public bool $back = false, public ?string $actorId = null) {}
}
