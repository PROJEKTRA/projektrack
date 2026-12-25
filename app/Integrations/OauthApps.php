<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Api\ApiScopes;
use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The apps an administrator registered. */
final class OauthApps
{
    private const int MAX = 50;

    public function __construct(private readonly ApiScopes $scopes, private readonly AuditLog $audit) {}

    /**
     * What an app may ask for. Administration and issuing documents need the
     * person themself, with a fresh code, so no app gets them.
     *
     * @return array<string, string> scope => label identifier
     */
    public function scopes(): array
    {
        return array_filter($this->scopes->all(), fn (string $scope): bool => ! in_array($scope, ['core:admin', 'core:privacy', 'core:people'], true) && ! str_ends_with($scope, ':issue'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param  list<string>  $redirects
     * @param  list<string>  $scopes
     * @return array{app: OauthApp, secret: string|null} the secret is shown once
     */
    public function create(string $name, array $redirects, array $scopes, bool $confidential, int $perMinute, User $actor): array
    {
        if (OauthApp::query()->count() >= self::MAX) {
            throw ValidationException::withMessages(['name' => __('core:integrations.many', ['limit' => self::MAX])]);
        }
        foreach ($redirects as $redirect) {
            if (! self::mayReturnTo($redirect)) {
                throw ValidationException::withMessages(['redirects' => __('core:integrations.apps.redirect_bad', ['address' => $redirect])]);
            }
        }
        $secret = $confidential ? Str::random(43) : null;
        $app = OauthApp::query()->create(['name' => $name, 'secret' => $secret === null ? null : hash('sha256', $secret), 'redirects' => array_values(array_unique($redirects)), 'scopes' => array_values(array_unique($scopes)), 'per_minute' => $perMinute]);
        $this->audit->record('oauth.app_created', $app, ['name' => $name, 'scopes' => $app->scopes, 'redirects' => $app->redirects], $actor);

        return ['app' => $app, 'secret' => $secret];
    }

    public function delete(OauthApp $app, User $actor): void
    {
        $this->audit->record('oauth.app_deleted', $app, ['name' => $app->name], $actor);
        // What people allowed it, and its tokens, go with it.
        $app->delete();
    }

    /** HTTPS anywhere, or plain HTTP to the person's own machine (RFC 8252). */
    private static function mayReturnTo(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['fragment']) || isset($parts['user']) || ($parts['host'] ?? '') === '' || preg_match('/[\s\x00-\x1f*]/', $url) === 1) {
            return false;
        }

        return ($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['127.0.0.1', '[::1]', 'localhost'], true));
    }
}
