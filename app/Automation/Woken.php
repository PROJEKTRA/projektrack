<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * What a rule waits for has happened: it goes on before its time is over.
 */
final readonly class Woken implements ShouldDispatchAfterCommit
{
    /** @param string $key as given in Done::$wake */
    public function __construct(public string $key) {}
}
