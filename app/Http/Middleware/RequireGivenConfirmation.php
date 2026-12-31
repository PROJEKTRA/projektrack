<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

/**
 * Beside RequirePassword, for what somebody at a computer left open right after the sign-in must not do:
 * the sign-in does not count here, only a confirmation the person gave since (S-2150).
 */
final class RequireGivenConfirmation extends RequireRecentConfirmation
{
    protected bool $signInCounts = false;
}
