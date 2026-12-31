<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's session middleware, except that the address of a shared
 * link (S-0987) is never kept as the "previous URL": it holds the token, and
 * sessions are stored unencrypted. A downloaded file is no page to return to
 * either: an error on the page it was downloaded from has to be shown there.
 * Nor is a background request for JSON: with no Referer sent, back() would
 * open its answer instead of the page.
 *
 * A live preview or a proposal of AI (KeepFlash) only reads the session. Every request writes all of
 * it back at its end, so one that runs beside a save would undo what the save left
 * there, and bring back a session that was ended meanwhile, with its cookie.
 */
class StartSession extends BaseStartSession
{
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        return parent::handleStatefulRequest($request, $session, function (Request $request) use ($next): mixed {
            $response = $next($request);
            $request->attributes->set('download', $response instanceof Response && $response->headers->has('Content-Disposition'));

            return $response;
        });
    }

    protected function storeCurrentUrl(Request $request, $session)
    {
        if ($request->routeIs('shared.*', 'licensing.buy.*', 'signup.*', 'service_desk.stop.*') || $request->attributes->get('download') === true || $request->wantsJson()) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }

    protected function addCookieToResponse(Response $response, Session $session)
    {
        if (! $this->onlyReads(request(), $session) || $this->keepAlive($session)) {
            parent::addCookieToResponse($response, $session);

            return;
        }
        // Set by the CSRF middleware from the copy this request holds: it may be an old one by now.
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'XSRF-TOKEN') {
                $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }

    protected function saveSession($request)
    {
        if (! $this->onlyReads($request, $request->session())) {
            parent::saveSession($request);
        }
    }

    /** A session that began with this very request (signed in by the "remember me" cookie) is kept as usual. */
    private function onlyReads(Request $request, Session $session): bool
    {
        return KeepFlash::covers($request) && $request->cookies->get($session->getName()) === $session->getId();
    }

    /**
     * Who types for hours sends such requests only: now and then they move the time of the last activity,
     * and nothing else. False when it is recent, or the session was ended meanwhile.
     *
     * shortcut: for sessions in the database, as installations keep them; add the other drivers when one is supported.
     */
    private function keepAlive(Session $session): bool
    {
        if (config('session.driver') !== 'database') {
            return false;
        }
        $connection = config('session.connection');
        $now = now()->getTimestamp();

        return DB::connection(is_string($connection) ? $connection : null)->table(config()->string('session.table'))->where('id', $session->getId())
            ->where('last_activity', '<', $now - $this->getSessionLifetimeInSeconds() / 4)->update(['last_activity' => $now]) > 0;
    }
}
