<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Concerns;

use App\Auth\ConfirmedIdentity;
use App\Auth\CurrentPassword;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @return array<int, Password|ValidationRule|array<mixed>|string>
     */
    protected function passwordRules(): array
    {
        return ['required', 'string', Password::default(), 'confirmed'];
    }

    /**
     * Get the validation rules used to validate the current password.
     *
     * @return array<int, Password|ValidationRule|array<mixed>|string>
     */
    protected function currentPasswordRules(): array
    {
        return ['bail', 'required', 'string', new CurrentPassword];
    }

    /**
     * The password, or a code for users with two-factor authentication (SEC-57).
     *
     * @return array<int, ValidationRule|string>
     */
    protected function confirmedIdentityRules(): array
    {
        return ['bail', 'required', 'string', new ConfirmedIdentity];
    }
}
