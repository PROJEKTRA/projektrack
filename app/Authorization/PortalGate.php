<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Throwable;

/**
 * What an account of a customer reaches (S-1970, ADR-0012): routes that say "access:portal", what is open to
 * everybody, and the own password and second factor. All others do not exist for it, also those added later.
 */
final readonly class PortalGate
{
    /** Name of the first page of the portal; the module that brings a portal gives it to its route. */
    public const string HOME = 'portal.home';

    private const array OWN = [
        'logout', 'security.edit', 'user-password.update', 'password.confirm', 'password.confirm.store', 'password.confirmation',
        'two-factor.enable', 'two-factor.disable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key',
        'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes', 'two-factor.new-app.store', 'two-factor.new-app.show', 'two-factor.new-app.update',
    ];

    public function __construct(private Preview $preview) {}

    /** Whose portal this request shows: the account itself, or the one somebody looks as (S-1786); null for staff. */
    public function visitor(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }
        $visitor = $user->user_type === UserType::Portal || ! $request->hasSession() ? $user : $this->preview->seenPerson($request->session());

        return $visitor?->user_type === UserType::Portal ? $visitor : null;
    }

    public function opens(Request $request): bool
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return false;
        }

        return self::isMarked($route)
            // Pages of the sign-in lead somebody who is signed in to their start.
            || in_array('access:public', $route->gatherMiddleware(), true) || in_array('guest:web', $route->gatherMiddleware(), true)
            || in_array($route->getName(), self::OWN, true)
            || ($route->getName() === 'preview.destroy' && $request->user()?->user_type !== UserType::Portal);
    }

    /** Where an account of the portal starts; an address it asked for before signing in only if it is one of the portal. */
    public static function start(?string $intended = null): string
    {
        if ($intended !== null) {
            try {
                if (self::isMarked(Routes::getRoutes()->match(Request::create($intended)))) {
                    return $intended;
                }
            } catch (Throwable) {
                // No address of this program.
            }
        }

        return Routes::has(self::HOME) ? route(self::HOME) : abort(404);
    }

    private static function isMarked(Route $route): bool
    {
        return in_array('access:portal', $route->gatherMiddleware(), true);
    }
}
