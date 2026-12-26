<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Auth\Oidc\IdentityProvider;
use App\Auth\Oidc\OidcClient;
use App\Auth\Oidc\OidcFailed;
use App\Http\Controllers\Controller;
use App\Integrations\Chat;
use App\Integrations\OauthApp;
use App\Integrations\OauthApps;
use App\Integrations\Webhook;
use App\Integrations\WebhookCall;
use App\Integrations\Webhooks;
use App\Support\Lists;
use App\Support\PublicAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Connections: sign-in with another account (PRD-INT-06), apps and
 * webhooks (PRD-INT-02), the chat tool (BL-064). Behind a fresh password; secrets are shown once.
 */
class IntegrationController extends Controller
{
    private const int MAX_PROVIDERS = 5;

    public function __construct(private readonly OauthApps $apps, private readonly Webhooks $webhooks, private readonly AuditLog $audit, private readonly OidcClient $oidc, private readonly Chat $chat) {}

    public function index(): Response
    {
        return Inertia::render('admin/Integrations', [
            ...$this->state(),
            'scopes' => array_map(fn (string $scope, string $label): array => ['value' => $scope, 'text' => __($label)], array_keys($this->apps->scopes()), array_values($this->apps->scopes())),
            'events' => $this->webhooks->events(),
            'callbacks' => IdentityProvider::query()->get(['id'])->mapWithKeys(fn (IdentityProvider $p): array => [$p->id => route('sso.callback', $p->id)])->all(),
            'addresses' => ['authorize' => route('oauth.authorize'), 'token' => route('oauth.token'), 'revoke' => route('oauth.revoke')],
        ]);
    }

    public function storeProvider(Request $request): RedirectResponse
    {
        $this->makeProvider($request);

        return $this->done('provider_added');
    }

    public function destroyProvider(Request $request, string $provider): RedirectResponse
    {
        $this->dropProvider($request, $provider);

        return $this->done('deleted');
    }

    public function storeApp(Request $request): RedirectResponse
    {
        $made = $this->makeApp($request);
        Inertia::flash('secret', ['kind' => 'app', 'id' => $made['app']->id, 'text' => $made['secret']]);

        return $this->done('app_added');
    }

    public function destroyApp(Request $request, string $app): RedirectResponse
    {
        $this->apps->delete(OauthApp::query()->findOrFail($app), $this->currentUser($request));

        return $this->done('deleted');
    }

    public function storeWebhook(Request $request): RedirectResponse
    {
        $made = $this->makeWebhook($request);
        Inertia::flash('secret', ['kind' => 'webhook', 'id' => $made['webhook']->id, 'text' => $made['secret']]);

        return $this->done('webhook_added');
    }

    public function updateWebhook(Request $request, string $webhook): RedirectResponse
    {
        $this->switchWebhook($request, $webhook);

        return $this->done('saved');
    }

    public function tryWebhook(string $webhook): RedirectResponse
    {
        $this->webhooks->try(Webhook::query()->findOrFail($webhook));

        return $this->done('webhook_tried');
    }

    public function destroyWebhook(Request $request, string $webhook): RedirectResponse
    {
        $this->webhooks->delete(Webhook::query()->findOrFail($webhook), $this->currentUser($request));

        return $this->done('deleted');
    }

    public function storeChat(Request $request): RedirectResponse
    {
        $this->saveChat($request);

        return $this->done('chat_saved');
    }

    public function destroyChat(Request $request): RedirectResponse
    {
        $this->chat->remove($this->currentUser($request));

        return $this->done('deleted');
    }

    public function tryChat(Request $request): RedirectResponse
    {
        $sent = $this->chat->test($this->currentUser($request));
        Inertia::flash('toast', ['type' => $sent ? 'success' : 'warning', 'message' => __($sent ? 'core:integrations.chat.tried' : 'core:integrations.chat.not_delivered')]);

        return to_route('admin.integrations.index');
    }

    #[ApiOperation(summary: 'Sign-in providers, apps and webhooks of the company, without their secrets, and the events a webhook can listen to', scope: 'core:admin', permission: 'core.settings.manage', response: ['providers' => [['id' => 'string', 'name' => 'string', 'issuer' => 'string', 'client_id' => 'string']], 'apps' => [['id' => 'string', 'name' => 'string', 'confidential' => 'boolean', 'redirects' => ['string'], 'scopes' => ['string'], 'per_minute' => 'integer']], 'webhooks' => [['id' => 'string', 'name' => 'string', 'url' => 'string', 'events' => ['string'], 'active' => 'boolean', 'calls' => [['id' => 'string', 'event' => 'string', 'status' => 'string', 'attempts' => 'integer', 'answer' => 'integer|null', 'at' => 'string']]]], 'chat' => ['host' => 'string|null'], 'events' => [['value' => 'string', 'text' => 'string']]], tag: 'Connections')]
    public function list(): JsonResponse
    {
        return response()->json([...$this->state(), 'events' => $this->webhooks->events()]);
    }

    #[ApiOperation(summary: 'Delete a sign-in provider; people sign in with their password again', scope: 'core:admin', permission: 'core.settings.manage', response: ['deleted' => 'boolean'], tag: 'Connections')]
    public function removeProvider(Request $request, string $provider): JsonResponse
    {
        $this->dropProvider($request, $provider);

        return response()->json(['deleted' => true]);
    }

    #[ApiOperation(summary: 'Register an app for OAuth 2.0; the answer holds its secret once', scope: 'core:admin', permission: 'core.settings.manage', response: ['client_id' => 'string', 'client_secret' => 'string|null'], request: ['name' => 'string', 'redirects' => ['string'], 'scopes' => ['string'], 'confidential' => 'boolean', 'per_minute' => 'integer'], status: 201, tag: 'Connections')]
    public function addApp(Request $request): JsonResponse
    {
        $made = $this->makeApp($request);

        return response()->json(['client_id' => $made['app']->id, 'client_secret' => $made['secret']], 201);
    }

    #[ApiOperation(summary: 'Delete an app; its access ends at once', scope: 'core:admin', permission: 'core.settings.manage', response: ['deleted' => 'boolean'], tag: 'Connections')]
    public function removeApp(Request $request, string $app): JsonResponse
    {
        $this->apps->delete(OauthApp::query()->findOrFail($app), $this->currentUser($request));

        return response()->json(['deleted' => true]);
    }

    #[ApiOperation(summary: 'Add a webhook; the answer holds the secret of its signature once', scope: 'core:admin', permission: 'core.settings.manage', response: ['id' => 'string', 'secret' => 'string'], request: ['name' => 'string', 'url' => 'string', 'events' => ['string']], status: 201, tag: 'Connections')]
    public function addWebhook(Request $request): JsonResponse
    {
        $made = $this->makeWebhook($request);

        return response()->json(['id' => $made['webhook']->id, 'secret' => $made['secret']], 201);
    }

    #[ApiOperation(summary: 'Switch a webhook on or off', scope: 'core:admin', permission: 'core.settings.manage', response: ['active' => 'boolean'], request: ['active' => 'boolean'], tag: 'Connections')]
    public function changeWebhook(Request $request, string $webhook): JsonResponse
    {
        return response()->json(['active' => $this->switchWebhook($request, $webhook)]);
    }

    #[ApiOperation(summary: 'Send a test call', scope: 'core:admin', permission: 'core.settings.manage', response: ['queued' => 'boolean'], status: 202, tag: 'Connections')]
    public function testWebhook(string $webhook): JsonResponse
    {
        $this->webhooks->try(Webhook::query()->findOrFail($webhook));

        return response()->json(['queued' => true], 202);
    }

    #[ApiOperation(summary: 'Delete a webhook', scope: 'core:admin', permission: 'core.settings.manage', response: ['deleted' => 'boolean'], tag: 'Connections')]
    public function removeWebhook(Request $request, string $webhook): JsonResponse
    {
        $this->webhooks->delete(Webhook::query()->findOrFail($webhook), $this->currentUser($request));

        return response()->json(['deleted' => true]);
    }

    #[ApiOperation(summary: 'Set the incoming webhook address of the chat tool; it is kept encrypted and only its host is shown again. Audited as chat.address_set.', scope: 'core:admin', permission: 'core.settings.manage', response: ['host' => 'string'], request: ['url' => 'string'], tag: 'Connections')]
    public function setChat(Request $request): JsonResponse
    {
        $this->saveChat($request);

        return response()->json(['host' => $this->chat->host()]);
    }

    #[ApiOperation(summary: 'Remove the address of the chat tool; nothing is sent to it any more. Audited as chat.address_removed.', scope: 'core:admin', permission: 'core.settings.manage', response: ['deleted' => 'boolean'], tag: 'Connections')]
    public function removeChat(Request $request): JsonResponse
    {
        $this->chat->remove($this->currentUser($request));

        return response()->json(['deleted' => true]);
    }

    #[ApiOperation(summary: 'Send a fixed test message to the chat tool now and say whether it was taken; 409 while there is no address. Audited as chat.tested.', scope: 'core:admin', permission: 'core.settings.manage', response: ['delivered' => 'boolean'], tag: 'Connections')]
    public function testChat(Request $request): JsonResponse
    {
        abort_unless($this->chat->enabled(), 409);

        return response()->json(['delivered' => $this->chat->test($this->currentUser($request))]);
    }

    private function saveChat(Request $request): void
    {
        $request->validate(['url' => ['required', 'string', 'max:500']]);
        $this->chat->set($request->string('url')->trim()->toString(), $this->currentUser($request));
    }

    private function makeProvider(Request $request): IdentityProvider
    {
        $request->validate(['name' => ['required', 'string', 'max:80'], 'issuer' => ['required', 'string', 'max:500'], 'client_id' => ['required', 'string', 'max:255'], 'client_secret' => ['nullable', 'string', 'max:1000']]);
        if (IdentityProvider::query()->count() >= self::MAX_PROVIDERS) {
            throw ValidationException::withMessages(['name' => __('core:integrations.many', ['limit' => self::MAX_PROVIDERS])]);
        }
        $issuer = $request->string('issuer')->trim()->toString();
        if (! PublicAddress::looksRight($issuer)) {
            throw ValidationException::withMessages(['issuer' => __('core:integrations.address_bad')]);
        }
        try {
            // Asked now, so a typing mistake shows here and not at the next sign-in.
            $this->oidc->discover($issuer);
        } catch (OidcFailed $e) {
            Log::notice('Sign-in provider not added', ['reason' => $e->getMessage()]);
            throw ValidationException::withMessages(['issuer' => __('core:integrations.sso.not_found')]);
        }
        $secret = $request->string('client_secret')->trim()->toString();
        $provider = IdentityProvider::query()->create(['name' => $request->string('name')->trim()->toString(), 'issuer' => $issuer, 'client_id' => $request->string('client_id')->trim()->toString(), 'client_secret' => $secret === '' ? null : $secret]);
        $this->audit->record('sso.provider_added', $provider, ['name' => $provider->name, 'issuer' => $issuer], $this->currentUser($request));

        return $provider;
    }

    private function dropProvider(Request $request, string $id): void
    {
        $provider = IdentityProvider::query()->findOrFail($id);
        $this->audit->record('sso.provider_deleted', $provider, ['name' => $provider->name, 'issuer' => $provider->issuer], $this->currentUser($request));
        $provider->delete();
    }

    /** @return array{app: OauthApp, secret: string|null} */
    private function makeApp(Request $request): array
    {
        $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'redirects' => ['required', 'array', 'min:1', 'max:10'],
            'redirects.*' => ['required', 'string', 'max:500'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(array_keys($this->apps->scopes()))],
            'confidential' => ['required', 'boolean'],
            'per_minute' => ['required', 'integer', 'min:1', 'max:600'],
        ]);

        return $this->apps->create($request->string('name')->trim()->toString(), Lists::strings($request->array('redirects')), Lists::strings($request->array('scopes')), $request->boolean('confidential'), $request->integer('per_minute'), $this->currentUser($request));
    }

    /** @return array{webhook: Webhook, secret: string} */
    private function makeWebhook(Request $request): array
    {
        $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'url' => ['required', 'string', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(array_column($this->webhooks->events(), 'value'))],
        ]);

        return $this->webhooks->create($request->string('name')->trim()->toString(), $request->string('url')->trim()->toString(), Lists::strings($request->array('events')), $this->currentUser($request));
    }

    private function switchWebhook(Request $request, string $id): bool
    {
        $request->validate(['active' => ['required', 'boolean']]);
        $on = $request->boolean('active');
        $this->webhooks->switch(Webhook::query()->findOrFail($id), $on, $this->currentUser($request));

        return $on;
    }

    private function done(string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __("core:integrations.done.{$what}")]);

        return to_route('admin.integrations.index');
    }

    /** @return array{providers: list<array<string, mixed>>, apps: list<array<string, mixed>>, webhooks: list<array<string, mixed>>, chat: array{host: string|null}} */
    private function state(): array
    {
        return [
            'providers' => array_values(IdentityProvider::query()->orderBy('name')->get()->map(fn (IdentityProvider $p): array => ['id' => $p->id, 'name' => $p->name, 'issuer' => $p->issuer, 'client_id' => $p->client_id])->all()),
            'apps' => array_values(OauthApp::query()->orderBy('name')->get()->map(fn (OauthApp $a): array => ['id' => $a->id, 'name' => $a->name, 'confidential' => $a->secret !== null, 'redirects' => $a->redirects, 'scopes' => $a->scopes, 'per_minute' => $a->per_minute])->all()),
            'webhooks' => array_values(Webhook::query()->orderBy('name')->get()->map(fn (Webhook $w): array => [
                'id' => $w->id, 'name' => $w->name, 'url' => (string) parse_url($w->url, PHP_URL_HOST), 'events' => $w->events, 'active' => $w->active,
                'calls' => array_values(WebhookCall::query()->where('webhook_id', $w->id)->orderByDesc('id')->limit(5)->get()->map(fn (WebhookCall $c): array => ['id' => $c->id, 'event' => $c->event, 'status' => $c->status, 'attempts' => $c->attempts, 'answer' => $c->answer, 'at' => $c->created_at->toIso8601String()])->all()),
            ])->all()),
            'chat' => ['host' => $this->chat->host()],
        ];
    }
}
