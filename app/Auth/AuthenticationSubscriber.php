<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Api\ApiTokens;
use App\Auth\TwoFactor\TwoFactorReset;
use App\Authorization\PortalGate;
use App\Authorization\UserType;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

/**
 * Account lock and session rules around sign-in events (S-0903).
 */
final class AuthenticationSubscriber
{
    public function __construct(
        private readonly LoginThrottle $throttle,
        private readonly Sessions $sessions,
    ) {}

    /** @return array<class-string, string> */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Failed::class => 'failed',
            TwoFactorAuthenticationFailed::class => 'twoFactorFailed',
            Login::class => 'login',
            ValidTwoFactorAuthenticationCodeProvided::class => 'secondFactorGiven',
            PasswordReset::class => 'passwordReset',
            TwoFactorReset::class => 'twoFactorRemoved',
            TwoFactorAuthenticationDisabled::class => 'twoFactorRemoved',
            TwoFactorAuthenticationConfirmed::class => 'twoFactorConfirmed',
        ];
    }

    public function failed(Failed $event): void
    {
        $email = $event->credentials['email'] ?? null;

        if (is_string($email)) {
            $this->count($email);
        }
    }

    public function twoFactorFailed(TwoFactorAuthenticationFailed $event): void
    {
        $this->count($event->user->email);
    }

    public function login(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        // Only a sign-in with the password ends failures and makes the device
        // known. The guard already has its user when a remember-me cookie was
        // used (SEC-53) or renewed for the current session (Sessions, SEC-54).
        if (! Auth::guard($event->guard)->hasUser()) {
            $this->throttle->signedIn($event->user);
        }

        $request = request();

        if ($request->hasSession()) {
            $this->sessions->start($request->session(), $event->user);
            // Whichever way they sign in, accounts of customers get to the portal (S-1970).
            if ($event->user->user_type === UserType::Portal) {
                $intended = $request->session()->get('url.intended');
                $request->session()->put('url.intended', PortalGate::start(is_string($intended) ? $intended : null));
            }
        }
    }

    /** A code at sign-in is what a confirmation would ask for a moment later (S-2150). The guard signs in right after. */
    public function secondFactorGiven(ValidTwoFactorAuthenticationCodeProvided $event): void
    {
        if (request()->hasSession()) {
            app(Confirmation::class)->signedIn(request()->session(), $event->user);
        }
    }

    /** A reset password ends every session of the account. */
    public function passwordReset(PasswordReset $event): void
    {
        if ($event->user instanceof User) {
            $this->sessions->endAll($event->user);
            // Proof of the mailbox: the owner gets in again at once.
            $this->throttle->clear($event->user->email);
        }
    }

    /** A removed second factor ends the user's API tokens (S-0913). */
    public function twoFactorRemoved(TwoFactorReset|TwoFactorAuthenticationDisabled $event): void
    {
        $user = $event instanceof TwoFactorReset
            ? User::query()->withoutGlobalScopes()->find($event->userId)
            : $event->user;

        if ($user instanceof User) {
            // Resolved here, not in the constructor: subscribers are built at boot,
            // where the audit log (and its key) may not be available yet.
            app(ApiTokens::class)->revokeAll($user, 'two_factor_removed');
        }
    }

    /** Sessions from before the second factor end: they were confirmed with the password only (SEC-59). */
    public function twoFactorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $request = request();

        if ($request->hasSession()) {
            $this->sessions->endOthers($event->user, $request->session());
        }
        // The same holds for a passkey made with the password only (S-1802).
        $this->sessions->endPasskeys($event->user);
    }

    private function count(string $email): void
    {
        if ($this->throttle->failed($email) > 0) {
            event(new Lockout(request()));
        }
    }
}
