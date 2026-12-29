<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

/** What an action made or changed: its id for the steps that need it, its name and where to open it. */
final readonly class Done
{
    public function __construct(public string $id, public string $text, public ?string $url = null) {}
}
