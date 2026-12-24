<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Settings;

/**
 * Settings of a component are about to be stored. A listener refuses values that
 * do not fit each other or what was done already with a ValidationException.
 */
final readonly class SettingsSaving
{
    /** @param  array<string, mixed>  $values  validated and cast, by setting name */
    public function __construct(public string $component, public array $values) {}
}
