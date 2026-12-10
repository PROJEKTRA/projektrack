<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Validation\Validator;

/**
 * ConfirmIdentity as a field of a form: the password, or a code for users with
 * two-factor authentication (SEC-57). Not for changing the password, which
 * needs the old one (CurrentPassword).
 */
final class ConfirmedIdentity implements ValidationRule, ValidatorAwareRule
{
    private Validator $validator;

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // The form fails anyway: no code is used up for it.
        if ($this->validator->errors()->isNotEmpty()) {
            return;
        }

        $user = request()->user();
        if (! app(ConfirmIdentity::class)($user, $value)) {
            $fail(self::message($user));
        }
    }

    public static function message(mixed $user): string
    {
        return $user instanceof User && ConfirmIdentity::acceptsCode($user)
            ? __('core:auth.confirm_password.code_invalid')
            : __('core:auth.password');
    }
}
