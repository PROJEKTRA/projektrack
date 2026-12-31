<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Auth;

use App\Audit\AuditLog;
use App\Auth\AllowedNetworks;
use App\Auth\Oidc\Identities;
use App\Auth\Oidc\IdentityProvider;
use App\Auth\Oidc\OidcClient;
use App\Auth\Oidc\OidcFailed;
use App\Auth\TwoFactor\TwoFactorLoginRequest;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in with an account elsewhere (PRD-INT-06). A second factor set up here
 * is still asked for, as after the password.
 *
 * @phpstan-import-type Attempt from OidcClient
 */
class SsoController extends Controller
{
    private const string KEY = 'sso.attempt';

    public function start(Request $request, string $provider, OidcClient $client): Response
    {
        return $this->go($request, IdentityProvider::query()->findOrFail($provider), $client, null);
    }

    /** A signed-in person connects an account of theirs. */
    public function connect(Request $request, string $provider, OidcClient $client): Response
    {
        return $this->go($request, IdentityProvider::query()->findOrFail($provider), $client, $this->currentUser($request));
    }

    public function disconnect(Request $request, string $identity, Identities $identities): RedirectResponse
    {
        $identities->disconnect($identity, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:sso.disconnected')]);

        return to_route('settings.apps');
    }

    public function callback(Request $request, string $provider, OidcClient $client, Identities $identities, AuditLog $audit, AllowedNetworks $networks): RedirectResponse
    {
        $attempt = $request->session()->pull(self::KEY);
        $user = $request->user();
        $connecting = is_array($attempt) && is_string($attempt['user'] ?? null);
        $back = $connecting ? 'settings.apps' : 'login';
        try {
            if (! is_array($attempt) || ! is_string($request->query('code')) || ! is_string($request->query('state'))) {
                throw new OidcFailed('no answer to a sign-in from here');
            }
            /** @var Attempt $attempt */
            // Each provider has an address of its own, so one cannot get the answer of another.
            $provider = ($attempt['provider'] === strtolower($provider) ? IdentityProvider::query()->find($attempt['provider']) : null) ?? throw new OidcFailed('provider is gone');
            $issuer = $request->query('iss');
            $identity = $client->finish($provider, $attempt, $request->query('state'), $request->query('code'), is_string($issuer) ? $issuer : null, route('sso.callback', $provider->id));
            if ($attempt['user'] !== null) {
                if (! $user instanceof User || $user->id !== $attempt['user']) {
                    throw new OidcFailed('another person is signed in');
                }
                $identities->connect($provider, $identity, $user);
                Inertia::flash('toast', ['type' => 'success', 'message' => __('core:sso.connected')]);

                return to_route('settings.apps');
            }
            // Never over somebody who signed in meanwhile: their open period would go to another person (S-2150).
            if ($user !== null) {
                throw new OidcFailed('somebody signed in meanwhile');
            }
            $found = $identities->find($provider, $identity);
            if ($found === null) {
                $audit->record('sso.refused', $provider, ['reason' => 'nobody']);

                return $this->refuse($request, $back, 'core:sso.nobody');
            }
            if (! $networks->admits($found, $request)) {
                $audit->record('sso.refused', $found, ['reason' => 'address']);

                return $this->refuse($request, $back, 'core:sso.nobody');
            }
        } catch (ValidationException $e) {
            return $this->refuse($request, $back, 'core:sso.taken');
        } catch (OidcFailed $e) {
            Log::notice('Sign-in with another account refused', ['reason' => $e->getMessage()]);

            return $this->refuse($request, $back, 'core:sso.failed');
        }

        return $this->signIn($request, $found);
    }

    private function signIn(Request $request, User $user): RedirectResponse
    {
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->regenerate();
            $request->session()->put(['login.id' => $user->id, 'login.remember' => false, TwoFactorLoginRequest::STARTED => now()->getTimestamp()]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return to_route('two-factor.login');
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    private function go(Request $request, IdentityProvider $provider, OidcClient $client, ?User $user): Response
    {
        try {
            $start = $client->start($provider, route('sso.callback', $provider->id), $user?->id);
        } catch (OidcFailed $e) {
            Log::notice('Sign-in with another account not started', ['reason' => $e->getMessage()]);

            return $this->refuse($request, $user === null ? 'login' : 'settings.apps', 'core:sso.unreachable');
        }
        $request->session()->put(self::KEY, $start['attempt']);

        // The confirmation page comes here with a request of the application: the browser itself has to leave.
        return Inertia::location($start['url']);
    }

    private function refuse(Request $request, string $route, string $text): RedirectResponse
    {
        return to_route($route)->withErrors(['sso' => __($text)]);
    }
}
