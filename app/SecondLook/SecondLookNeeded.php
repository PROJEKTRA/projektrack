<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SecondLook;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Refuses what still needs the yes of a second person, on the page as in the API. */
final class SecondLookNeeded extends ValidationException
{
    public function __construct(public readonly Subject $subject)
    {
        $validator = Validator::make([], []);
        $validator->errors()->add('second_look', __('core:second_look.needed'));
        parent::__construct($validator);
    }
}
