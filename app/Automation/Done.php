<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use Carbon\CarbonImmutable;

/**
 * What a step did, or would do in a trial.
 *
 * @phpstan-import-type Step from AutomationSource
 */
final readonly class Done
{
    /**
     * @param  list<Step>  $next  steps to take before the others
     * @param  CarbonImmutable|null  $resumeAt  the other steps wait until then
     * @param  string|null  $wake  or until this key is raised with Woken
     * @param  array<string, string>  $values  words for the texts of the steps after this one
     * @param  list<string>  $reached  the addresses outside the step wrote to
     * @param  bool  $stop  what the rule was about is over: it ends here, and no other step is taken
     */
    public function __construct(public string $what, public array $next = [], public ?CarbonImmutable $resumeAt = null, public ?string $wake = null, public array $values = [], public array $reached = [], public bool $stop = false) {}
}
