<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Settings;

use App\Models\User;

/**
 * The company moves to another country, before anything was built on the old one (S-1787). A listener
 * refuses with a ValidationException what does not exist there, or resets what belongs to the old one.
 */
final readonly class CountryChanging
{
    /** @param  array<string, mixed>  $answers  what is saved in the same step, by the name of the field */
    public function __construct(public string $country, public array $answers, public User $actor) {}
}
