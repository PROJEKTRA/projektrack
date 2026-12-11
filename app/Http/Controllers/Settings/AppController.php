<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Settings;

use App\Auth\Oidc\IdentityProvider;
use App\Auth\Oidc\UserIdentity;
use App\Http\Controllers\Controller;
use App\Integrations\OauthApp;
use App\Integrations\OauthGrant;
use App\Integrations\OauthServer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Connected accounts: what a person signs in with, and the apps that act for them. */
class AppController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $this->currentUser($request);
        $mine = UserIdentity::query()->where('user_id', $user->id)->get()->keyBy('provider_id');
        $grants = OauthGrant::query()->where('user_id', $user->id)->whereNotNull('refresh')->where('expires_at', '>', now())->get()->groupBy('app_id');

        return Inertia::render('settings/Apps', [
            'providers' => array_values(IdentityProvider::query()->orderBy('name')->get()->map(fn (IdentityProvider $p): array => ['id' => $p->id, 'name' => $p->name, 'identity' => $mine->get($p->id)?->id])->all()),
            'apps' => array_values(OauthApp::query()->whereIn('id', $grants->keys())->orderBy('name')->get()->map(fn (OauthApp $a): array => ['id' => $a->id, 'name' => $a->name, 'since' => $grants->get($a->id)?->sortBy('created_at')->first()?->created_at->toIso8601String()])->all()),
        ]);
    }

    public function withdraw(Request $request, string $app, OauthServer $server): RedirectResponse
    {
        $server->withdraw($app, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:connected.withdrawn')]);

        return to_route('settings.apps');
    }
}
