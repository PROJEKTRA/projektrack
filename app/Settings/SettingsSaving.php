<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Settings;

use App\Models\User;

/**
 * Settings of a component are about to be stored. A listener refuses values that
 * do not fit each other or what was done already with a ValidationException.
 */
final readonly class SettingsSaving
{
    /**
     * @param  array<string, mixed>  $values  validated and cast, by setting name
     * @param  string|null  $from  the first day (Y-m-d) the values count from, where the person was asked for one
     * @param  bool  $confirmed  the person was told what does not fit the new values and wants them
     */
    public function __construct(public string $component, public array $values, public User $actor, public ?string $from = null, public bool $confirmed = false) {}
}
