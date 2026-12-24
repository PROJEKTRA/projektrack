<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Http\Responses\PasswordConfirmedResponse as FortifyResponse;
use Symfony\Component\HttpFoundation\Response;

/** Opens the grace period after a confirmation on the confirmation page or in its dialog, and records it (S-1712). */
final class ConfirmedResponse implements PasswordConfirmedResponse
{
    public function __construct(private readonly Confirmation $confirmation, private readonly AuditLog $audit) {}

    /** @param  Request  $request */
    public function toResponse($request): Response
    {
        // A new session ID with each confirmation, so one known from before gains nothing; data and CSRF token stay.
        $request->session()->migrate(true);
        $for = $this->confirmation->confirmed($request->session(), $request->input('subject'));
        $user = $request->user();

        if ($user instanceof User) {
            $this->audit->record('auth.grace_opened', $user, [
                'minutes' => intdiv($this->confirmation->graceSeconds(), 60),
                'at_most_minutes' => intdiv(Confirmation::MAX_SECONDS, 60),
                // The sensitive action it was given for, if it was asked for one.
                'for' => $for,
            ], $user);
        }

        return (new FortifyResponse)->toResponse($request);
    }
}
