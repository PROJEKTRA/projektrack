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
     * @param  string|null  $action  key of another action of the module that carries it out
     * @param  string|null  $id  what it is about is there already, so later steps need not wait for it
     * @param  string|null  $page  its values are filled in there, and the person saves them on that page (S-1865)
     */
    public function __construct(public array $fields, public ?string $name = null, public ?string $makes = null, public ?string $note = null, public ?string $action = null, public ?string $id = null, public ?string $page = null) {}
}
