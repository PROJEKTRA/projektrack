<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

use RuntimeException;

/** A call without a usable answer. The message is the end of a string id "ai:errors.*". */
final class ModelFailed extends RuntimeException
{
    public function __construct(string $why, public readonly int $in = 0, public readonly int $out = 0)
    {
        parent::__construct($why);
    }
}
