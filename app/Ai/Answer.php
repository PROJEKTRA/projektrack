<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Ai;

/** A proposal. Nothing of it is kept or sent before it is checked. */
final readonly class Answer
{
    /**
     * @param  string  $request  id in the log, for the decision of the person
     * @param  array<array-key, mixed>  $fields  for a use case with fields; not checked yet
     */
    public function __construct(public string $request, public string $text, public array $fields = []) {}
}
