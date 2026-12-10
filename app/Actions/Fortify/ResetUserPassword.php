<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        // A deactivated account sets no password, with the answer of a wrong link (SEC-41).
        if ($user->deactivated_at !== null) {
            throw ValidationException::withMessages(['email' => __('passwords.token')]);
        }
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();
        // A temporary password an administrator set must really be replaced (QA-62).
        if ($user->must_change_password && Hash::check($input['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => __('core:settings.security.password.same_as_temporary')]);
        }

        $user->forceFill([
            'password' => $input['password'],
            // An own password ends a temporary one an administrator set (QA-62).
            'must_change_password' => false,
        ])->save();
    }
}
