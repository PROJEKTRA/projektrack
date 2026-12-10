<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse;
use Symfony\Component\HttpFoundation\Response;

/** Says what was wrong: the password, or the code where one is needed (SEC-57). */
final class FailedConfirmationResponse implements FailedPasswordConfirmationResponse
{
    /**
     * @param  Request  $request
     *
     * @throws ValidationException
     */
    public function toResponse($request): Response
    {
        $errors = ['password' => ConfirmedIdentity::message($request->user())];

        return $request->wantsJson() ? throw ValidationException::withMessages($errors) : back()->withErrors($errors);
    }
}
