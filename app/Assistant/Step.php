<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

/** One proposed action as a filled form. */
final readonly class Step
{
    /**
     * @param  list<Field>  $fields
     * @param  string|null  $name  what it would be called, for later steps that need it
     * @param  string|null  $makes  the kind of thing it makes: "company" or "project"
     * @param  string|null  $note  what the person has to know before it is done
     */
    public function __construct(public array $fields, public ?string $name = null, public ?string $makes = null, public ?string $note = null) {}
}
