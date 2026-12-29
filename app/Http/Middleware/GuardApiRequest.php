<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use App\Auth\AllowedNetworks;
use App\Auth\Confirmation;
use App\Authorization\Permissions;
use App\Authorization\TwoFactorRequirement;
use App\Authorization\UserType;
use App\Models\ApiToken;
use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rules for every /api/v1 request (S-0913), the API's counterpart of the
 * checks web requests run:
 * - deny by default: a route without a declared token scope is refused;
 * - the token user must still be allowed to use tokens;
 * - the request comes from an allowed network of the company, if it has any (S-1883);
 * - a user whose roles require two-factor authentication must have it set up.
 */
final class GuardApiRequest
{
    public function __construct(
        private readonly Permissions $permissions,
        private readonly TwoFactorRequirement $twoFactor,
        private readonly AllowedNetworks $networks,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $user = $request->user();

        abort_unless($route instanceof Route && self::declaresScope($route), 403);
        abort_unless($user instanceof User, 403);
        // For an account of a customer there is no API (S-1970).
        abort_if($user->user_type === UserType::Portal, 404);
        abort_unless($this->networks->admits($user, $request), 403);
        $token = $user->currentAccessToken();
        // An administrator chose the app and what it may do; own tokens need the permission.
        $app = $token instanceof ApiToken && is_string($token->app_id);
        // What asks for a fresh password on the page stays with the person.
        abort_if($app && self::needsPerson($route), 403);
        abort_unless($app || $this->permissions->allows($user, 'core.api_tokens.manage'), 403);
        abort_if($this->twoFactor->isRequired($user) && ! $user->hasEnabledTwoFactorAuthentication(), 403);

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }

    /** @var array<string, string> route name or its first part => the page these routes belong to */
    private const array ONE_PAGE = ['projects.rounding.update' => 'admin.settings.index', 'invoices.retention.update' => 'admin.settings.index', 'connections' => 'admin.integrations.index', 'company' => 'setup.basics', 'brand' => 'admin.brand.edit', 'users' => 'admin.users.index'];

    public static function needsPerson(Route $route): bool
    {
        $name = substr((string) $route->getName(), strlen('api.v1.'));
        // Pages of the administration have a name of their own; some have all their routes on one page.
        $page = self::ONE_PAGE[$name] ?? self::ONE_PAGE[explode('.', $name)[0]] ?? null;
        foreach ([$name, "admin.{$name}", ...($page === null ? [] : [$page])] as $candidate) {
            $page = Routes::getRoutes()->getByName($candidate);
            // The confirmation of every page, or the one of a single sensitive action.
            if ($page !== null && array_any($page->gatherMiddleware(), fn (mixed $m): bool => $m === RequirePassword::class || (is_string($m) && str_starts_with($m, Confirmation::MARKER)))) {
                return true;
            }
        }

        return false;
    }

    public static function declaresScope(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'scope:')) {
                return true;
            }
        }

        return false;
    }
}
