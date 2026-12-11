<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Something rules can start on. Modules raise it after the change; nobody
 * listens while the automation module is off.
 *
 * @phpstan-type Facts array<string, string|list<string>>
 */
final readonly class Happened implements ShouldDispatchAfterCommit
{
    /**
     * @param  string  $trigger  key as the source declares it, for example "work.created"
     * @param  Facts  $facts  what the settings of a trigger are compared with
     * @param  array<string, string>  $values  words for the texts of a rule, when there is no item to ask
     */
    public function __construct(
        public string $trigger,
        public ?string $itemId = null,
        public ?string $projectId = null,
        public ?string $actorId = null,
        public array $facts = [],
        public array $values = [],
    ) {}
}
