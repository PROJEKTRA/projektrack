<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\TwoFactor;

use App\Audit\AuditLog;
use App\Auth\Sessions;
use App\Models\User;
use App\Notifications\TwoFactorAppReplaced;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;
use Throwable;

/**
 * A new authenticator app in place of the old one, for example on a new phone
 * (BL-077). The new secret waits in the session; the old app stays in force
 * until a code of the new one proves that it works.
 */
final class NewAuthenticatorApp
{
    public const string SESSION_KEY = 'two_factor.new_app';

    public const int SETUP_SECONDS = 600;

    public function __construct(
        private readonly SingleUseCodes $provider,
        private readonly RecoveryCodes $codes,
        private readonly Sessions $sessions,
        private readonly AuditLog $audit,
    ) {}

    public function start(User $user, Session $session): void
    {
        // Encrypted: the session store may not be.
        $session->put(self::SESSION_KEY, [
            'secret' => Fortify::currentEncrypter()->encrypt($this->provider->generateSecretKey(32)),
            'replaces' => self::fingerprint($user),
            'started' => now()->getTimestamp(),
        ]);
    }

    /** The secret being set up, or null: none started, too old, or the app changed meanwhile. */
    public function secret(User $user, Session $session): ?string
    {
        $pending = $session->get(self::SESSION_KEY);

        if (! is_array($pending) || ! is_string($pending['secret'] ?? null) || ! is_int($pending['started'] ?? null)
            || ($pending['replaces'] ?? null) !== self::fingerprint($user)
            || ! $user->hasEnabledTwoFactorAuthentication()
            || now()->getTimestamp() - $pending['started'] > self::SETUP_SECONDS) {
            $session->forget(self::SESSION_KEY);

            return null;
        }

        $secret = Fortify::currentEncrypter()->decrypt($pending['secret']);

        return is_string($secret) ? $secret : null;
    }

    public function qrCodeSvg(User $user, string $secret): string
    {
        return (clone $user)->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret)])->twoFactorQrCodeSvg();
    }

    /**
     * Put the new app in force: new recovery codes, every other session and
     * API token ends, and the user is told by e-mail. False for a wrong code,
     * or when the account was reset or changed meanwhile.
     */
    public function confirm(User $user, Session $session, string $secret, string $code): bool
    {
        if (! $this->provider->verify($secret, $code)) {
            return false;
        }

        $replaced = DB::transaction(function () use ($user, $session, $secret): bool {
            // Read again under a lock: a reset at the same moment must win (SEC-64).
            $current = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if (! $current instanceof User || ! $current->hasEnabledTwoFactorAuthentication()
                || self::fingerprint($current) !== self::fingerprint($user) || $current->session_version !== $user->session_version) {
                return false;
            }

            $user->forceFill([
                'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
                'two_factor_confirmed_at' => now(),
            ])->save();
            $this->codes->issue($user);
            $this->audit->record('auth.two_factor_replaced', $user);
            $this->sessions->endOthers($user, $session);

            return true;
        });

        $session->forget(self::SESSION_KEY);
        if (! $replaced) {
            return false;
        }

        // Last: a mail server that fails must not leave the change half done.
        try {
            $user->notify(new TwoFactorAppReplaced);
        } catch (Throwable $e) {
            report($e);
        }

        return true;
    }

    /** Names the current secret without revealing it. */
    public static function fingerprint(User $user): string
    {
        return hash('sha256', (string) $user->two_factor_secret);
    }
}
