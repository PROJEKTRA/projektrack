<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Auth\AuthenticateUser;
use App\Auth\AuthenticationSubscriber;
use App\Auth\ConfirmedResponse;
use App\Auth\ConfirmIdentity;
use App\Auth\EnsureAccountIsNotLocked;
use App\Auth\FailedConfirmationResponse;
use App\Auth\Oidc\IdentityProvider;
use App\Auth\Passkeys\Passkeys as OwnPasskeys;
use App\Auth\Passkeys\UserPasskey;
use App\Auth\SignedOutResponse;
use App\Auth\StartTwoFactorChallenge;
use App\Auth\TwoFactor\DisableTwoFactorAuthentication;
use App\Auth\TwoFactor\EnableTwoFactorAuthentication;
use App\Auth\TwoFactor\GenerateNewRecoveryCodes;
use App\Auth\TwoFactor\RecoveryCodeController;
use App\Auth\TwoFactor\SingleUseCodes;
use App\Auth\TwoFactor\TwoFactorController;
use App\Auth\TwoFactor\TwoFactorLoginRequest;
use App\Auth\UniformPasswordResetLinkResponse;
use App\Http\Middleware\RequireRecentConfirmation;
use App\Models\User;
use App\SharedLinks\SharedLinks;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisable;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnable;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes as FortifyGenerate;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController as FortifyRecoveryCodeController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest as FortifyTwoFactorLoginRequest;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Two-factor per S-0904: hashed single-use recovery codes shown once, and
        // no switching off while a role requires it.
        $this->app->bind(FortifyEnable::class, EnableTwoFactorAuthentication::class);
        $this->app->bind(FortifyDisable::class, DisableTwoFactorAuthentication::class);
        $this->app->bind(FortifyGenerate::class, GenerateNewRecoveryCodes::class);
        $this->app->bind(FortifyTwoFactorLoginRequest::class, TwoFactorLoginRequest::class);
        $this->app->bind(FortifyRecoveryCodeController::class, RecoveryCodeController::class);
        $this->app->bind(TwoFactorAuthenticationController::class, TwoFactorController::class);
        $this->app->singleton(TwoFactorAuthenticationProvider::class, SingleUseCodes::class);

        $this->app->bind(LogoutResponse::class, SignedOutResponse::class);

        // S-0903: the reset link form answers the same for every address.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, UniformPasswordResetLinkResponse::class);
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, UniformPasswordResetLinkResponse::class);

        $this->app->bind(FailedPasswordConfirmationResponse::class, FailedConfirmationResponse::class);

        // S-1712: the grace period of the company instead of a fixed window, and the audit of it.
        $this->app->bind(PasswordConfirmedResponse::class, ConfirmedResponse::class);
        $this->app->bind(RequirePassword::class, RequireRecentConfirmation::class);

        // Passkeys have routes and rules of their own (S-1802): none of the package.
        Passkeys::ignoreRoutes();
        Passkeys::usePasskeyModel(UserPasskey::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // S-0903: a locked account name is refused first; credentials are
        // checked with equal cost for unknown addresses.
        Fortify::authenticateUsing(fn (Request $request): ?User => app(AuthenticateUser::class)($request));
        Fortify::authenticateThrough(fn (): array => [
            EnsureAccountIsNotLocked::class,
            StartTwoFactorChallenge::class,
            RedirectIfTwoFactorAuthenticatable::class,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
        ]);

        // Re-authentication: the password, or a code for users with two-factor authentication (SEC-57).
        Fortify::confirmPasswordsUsing(fn (mixed $user, mixed $password): bool => app(ConfirmIdentity::class)($user, $password));

        Event::subscribe(AuthenticationSubscriber::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
            'providers' => array_values(IdentityProvider::query()->orderBy('name')->get(['id', 'name'])->map(fn (IdentityProvider $p): array => ['id' => $p->id, 'name' => $p->name])->all()),
        ]));

        Fortify::resetPasswordView(function (Request $request) {
            // A link past its 60 minutes or already used says so at once instead of offering a form
            // that fails; an unknown address looks the same, so the page reveals no accounts.
            $token = $request->route('token');
            $email = $request->query('email');
            $user = is_string($email) ? User::query()->where('email', $email)->first() : null;
            // An invitation link checks the invitation tokens (UseInvitationBroker, BL-071).
            $broker = config('fortify.passwords');
            $valid = is_string($token) && $user !== null && PasswordBroker::broker(is_string($broker) ? $broker : null)->tokenExists($user, $token);

            return Inertia::render('auth/ResetPassword', [
                'email' => $valid ? $request->email : '',
                'token' => $valid ? $token : '',
                'expired' => ! $valid,
                'invite' => $broker === 'invites',
                'passwordRules' => Password::defaults()->toPasswordRulesString(),
            ]);
        });

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/ConfirmPassword', [
            'acceptsCode' => $request->user() instanceof User && ConfirmIdentity::acceptsCode($request->user()),
            'passkey' => $request->user() instanceof User && OwnPasskeys::canConfirm($request->user(), $request->getHost()),
        ]));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // Per address: App\Auth\LoginThrottle (progressive lock). Per IP: 20 per
        // minute, against spraying many addresses (security baseline section 2). IPv6 by /64 (S-1950).
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(20)->by('ip:'.SharedLinks::limitKey($request->ip())));

        // The question for a passkey tries nothing yet, so it uses up no sign-in of the same address.
        RateLimiter::for('passkey-question', fn (Request $request) => Limit::perMinute(60)->by('ip:'.SharedLinks::limitKey($request->ip())));
    }
}
