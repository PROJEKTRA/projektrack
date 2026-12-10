<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\TwoFactor;

use Illuminate\Contracts\Cache\Repository;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

/**
 * Authenticator codes that work once (SEC-63). Fortify accepts the code of the
 * next time step twice, and any code twice for two requests at the same time;
 * here the first request takes the code with one atomic step.
 */
final class SingleUseCodes extends TwoFactorAuthenticationProvider
{
    public function __construct(Google2FA $engine, private readonly Repository $used)
    {
        parent::__construct($engine, $used);
    }

    /**
     * @param  string  $secret
     * @param  string  $code
     */
    public function verify($secret, $code): bool
    {
        if (is_int($window = config('fortify-options.two-factor-authentication.window'))) {
            $this->engine->setWindow($window);
        }

        if ($this->engine->verifyKey($secret, $code) === false) {
            return false;
        }

        // Remembered longer than any code of the window stays valid.
        $seconds = ($this->engine->getWindow() * 2 + 2) * $this->engine->getKeyRegeneration();

        return $this->used->add('two_factor.used.'.hash('sha256', $secret.'|'.$code), true, $seconds);
    }
}
