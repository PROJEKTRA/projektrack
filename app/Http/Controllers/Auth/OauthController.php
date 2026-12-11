<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Integrations\OauthApp;
use App\Integrations\OauthApps;
use App\Integrations\OauthError;
use App\Integrations\OauthServer;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as Answer;

/** The pages and addresses of OAuth 2.0 for apps (PRD-INT-02). */
class OauthController extends Controller
{
    /** Shows a person what an app asks for. */
    public function ask(Request $request, OauthServer $server, OauthApps $apps): Response|Answer
    {
        $redirect = $request->string('redirect_uri')->toString();
        $app = $server->known($request->string('client_id')->toString(), $redirect) ?? abort(404);
        try {
            $asked = $server->asked($app, $redirect, $request->query());
        } catch (OauthError $e) {
            return Inertia::location(self::back($redirect, ['error' => $e->getMessage()], $request->query('state')));
        }
        $labels = $apps->scopes();

        return Inertia::render('auth/Authorize', [
            'app' => $app->name,
            'host' => parse_url($redirect, PHP_URL_HOST),
            'person' => $this->currentUser($request)->email,
            'scopes' => array_map(fn (string $s): string => (string) __($labels[$s] ?? $s), $asked['scopes']),
            'query' => $request->only(['client_id', 'redirect_uri', 'response_type', 'scope', 'state', 'code_challenge', 'code_challenge_method']),
        ]);
    }

    /** Everything is checked again: the page is only a page. */
    public function decide(Request $request, OauthServer $server): Answer
    {
        $request->validate(['allow' => ['required', 'boolean']]);
        $redirect = $request->string('redirect_uri')->toString();
        $app = $server->known($request->string('client_id')->toString(), $redirect) ?? abort(404);
        try {
            $asked = $server->asked($app, $redirect, $request->all());
            $answer = $request->boolean('allow') ? ['code' => $server->allow($asked, $this->currentUser($request))] : ['error' => 'access_denied'];
        } catch (OauthError $e) {
            $answer = ['error' => $e->getMessage()];
        }

        return Inertia::location(self::back($redirect, $answer, $request->input('state')));
    }

    public function token(Request $request, OauthServer $server): JsonResponse
    {
        return self::answer(function () use ($request, $server): array {
            $app = self::client($request, $server);
            $text = fn (string $key): string => $request->string($key)->toString();

            return match ($text('grant_type')) {
                'authorization_code' => $server->exchange($app, $text('code'), $text('redirect_uri'), $text('code_verifier')),
                'refresh_token' => $server->refresh($app, $text('refresh_token')),
                default => throw new OauthError('unsupported_grant_type'),
            };
        });
    }

    public function revoke(Request $request, OauthServer $server): JsonResponse
    {
        return self::answer(function () use ($request, $server): array {
            $server->revoke(self::client($request, $server), $request->string('token')->toString());

            return [];
        });
    }

    private static function client(Request $request, OauthServer $server): OauthApp
    {
        $id = (string) $request->getUser();

        return $id !== ''
            ? $server->client(rawurldecode($id), rawurldecode((string) $request->getPassword()))
            : $server->client($request->string('client_id')->toString(), $request->string('client_secret')->toString());
    }

    /** @param  Closure(): array<string, mixed>  $do */
    private static function answer(Closure $do): JsonResponse
    {
        // Without any app there is nothing here to be found.
        abort_unless(OauthApp::query()->exists(), 404);
        try {
            $response = response()->json((object) $do());
        } catch (OauthError $e) {
            $response = response()->json(['error' => $e->getMessage()], $e->getMessage() === 'invalid_client' ? 401 : 400);
        }

        return $response->header('Cache-Control', 'no-store');
    }

    /** @param  array<string, string>  $answer */
    private static function back(string $redirect, array $answer, mixed $state): string
    {
        // "iss" tells the app whose answer this is (RFC 9207).
        $query = http_build_query([...$answer, ...(is_string($state) && $state !== '' ? ['state' => $state] : []), 'iss' => url('/')], '', '&', PHP_QUERY_RFC3986);

        return $redirect.(str_contains($redirect, '?') ? '&' : '?').$query;
    }
}
