<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

use App\Models\User;

/**
 * One thing the assistant can propose (S-1862). The module it belongs to keeps
 * it: what it is called, what a command can fill, who may do it, and doing it
 * with the checks of its own page. It never issues, sends, deletes, pays,
 * approves or gives rights.
 *
 * "{module}:assistant.{key}" is its name for a person.
 */
interface Action
{
    /** Kept in the answers of the API, so it never changes. */
    public function key(): string;

    /** The module it belongs to: without it, or switched off, there is no such action. */
    public function module(): string;

    /** One line of English for the model: when it is meant and what each key holds. */
    public function shape(): string;

    /**
     * The keys the model may give, each with its kind: "text" (255 characters),
     * "long" (5,000), "name" (stands in a document as it is), "word" (one of those the shape names),
     * "day", "time", "number", "percent", "currency", "country", "yes" or "lines" (description, quantity, unit, price).
     *
     * @return array<string, 'text'|'long'|'name'|'word'|'day'|'time'|'number'|'percent'|'currency'|'country'|'yes'|'lines'>
     */
    public function takes(): array;

    /** @return list<string> what a token has to be allowed for it */
    public function scopes(): array;

    /** Whether the person may do it anywhere. */
    public function may(User $user): bool;

    /**
     * A filled form for the person to check. Names are matched among what the
     * person sees; what is not clear or not found stays open. Changes nothing.
     *
     * @throws Refused
     */
    public function propose(User $user, Given $given, Context $context): Step;

    /**
     * Does it, with the rights and checks of the page.
     *
     * @param  array<string, mixed>  $values  by the names of the fields
     */
    public function run(User $user, array $values): Done;
}
