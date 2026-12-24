<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Audit\AuditLog;
use App\Auth\TwoFactor\RecoveryCodes;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Re-authentication before sensitive actions (S-0903): the password, or for
 * users with two-factor authentication a current code of their authenticator
 * app or a recovery code, each used once. Their password is not enough: whoever
 * has it and a stolen session would need no second factor (SEC-57). Failures
 * count towards the account lock, so the code cannot be guessed.
 */
final class ConfirmIdentity
{
    public function __construct(
        private readonly LoginThrottle $throttle,
        private readonly TwoFactorAuthenticationProvider $twoFactor,
        private readonly RecoveryCodes $recoveryCodes,
    ) {}

    public function __invoke(mixed $user, mixed $secret): bool
    {
        if (! $user instanceof User || ! is_string($secret) || $secret === '') {
            return false;
        }

        if ($this->throttle->availableIn($user->email) > 0) {
            return false;
        }

        $confirmed = self::acceptsCode($user)
            ? $this->validCode($user, $secret) || $this->useRecoveryCode($user, $secret)
            : Hash::check($secret, $user->password);

        if (! $confirmed && $this->throttle->failed($user->email) > 0) {
            event(new Lockout(request()));
        }

        if ($confirmed) {
            $this->record($user, self::method($user, $secret));
        }

        return $confirmed;
    }

    /** Only a current code of the authenticator app, where the password is not enough (BL-076). */
    public function withCode(User $user, string $code): bool
    {
        if ($this->throttle->availableIn($user->email) > 0) {
            return false;
        }

        $confirmed = $this->validCode($user, $code);

        if (! $confirmed && $this->throttle->failed($user->email) > 0) {
            event(new Lockout(request()));
        }

        if ($confirmed) {
            $this->record($user, 'code');
        }

        return $confirmed;
    }

    /** Whether the user has two-factor authentication and the code is current. */
    public static function acceptsCode(User $user): bool
    {
        return $user->hasEnabledTwoFactorAuthentication();
    }

    /** Every successful re-confirmation is in the audit log (S-1712): how, never what was typed. */
    private function record(User $user, string $method): void
    {
        // Resolved here: the audit log needs its key, which the constructor must not depend on.
        app(AuditLog::class)->record('auth.identity_confirmed', $user, ['method' => $method], $user);
    }

    private static function method(User $user, string $secret): string
    {
        if (! self::acceptsCode($user)) {
            return 'password';
        }

        return preg_match('/^\s*(\d\s*){6}$/', $secret) === 1 ? 'code' : 'recovery_code';
    }

    /** Uses up the recovery code. */
    private function useRecoveryCode(User $user, string $code): bool
    {
        $match = $this->recoveryCodes->match($user, $code);
        if ($match === null) {
            return false;
        }

        try {
            $user->replaceRecoveryCode($match);
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    private function validCode(User $user, string $secret): bool
    {
        $code = preg_replace('/\s+/', '', $secret) ?? '';

        if (! self::acceptsCode($user) || preg_match('/^\d{6}$/', $code) !== 1 || ! is_string($user->two_factor_secret)) {
            return false;
        }

        $key = decrypt($user->two_factor_secret);

        return is_string($key) && $this->twoFactor->verify($key, $code);
    }
}
