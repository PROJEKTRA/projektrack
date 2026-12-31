<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Audit\AuditLog;
use App\Automation\Automations;
use App\Automation\Happened;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Signed calls to other systems when something happens (PRD-INT-02). A call
 * says what happened to which item and not what is in it: the receiver asks the
 * API with its own rights. Only an answer to a customer carries its text, which has
 * left the company already (S-1991). The signature is the HMAC-SHA256 of "<time>.<body>".
 */
final class Webhooks
{
    private const int MAX = 20;

    /** Given-up calls in a row after which a webhook is switched off. */
    private const int PATIENCE = 10;

    public const int KEEP_DAYS = 30;

    public function __construct(private readonly Automations $automations, private readonly PublicAddress $addresses, private readonly TenantContext $tenant, private readonly AuditLog $audit) {}

    /** @return list<array{value: string, text: string}> what may be listened to */
    public function events(): array
    {
        $found = [];
        $own = self::own();
        foreach ($own as $source) {
            foreach ($source->events() as $key => $label) {
                $found[] = ['value' => $key, 'text' => __($label)];
            }
        }
        foreach ($this->automations->sources() as $module => $source) {
            if (isset($own[$module]) || in_array($module, ['automation', 'automation_pro'], true)) {
                continue;
            }
            foreach ($source->triggers() as $trigger) {
                if (($trigger['manual'] ?? false) === false) {
                    $found[] = ['value' => $trigger['key'], 'text' => __($trigger['label'])];
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $events
     * @return array{webhook: Webhook, secret: string} the secret is shown once
     */
    public function create(string $name, string $url, array $events, User $actor): array
    {
        if (Webhook::query()->count() >= self::MAX) {
            throw ValidationException::withMessages(['name' => __('core:integrations.many', ['limit' => self::MAX])]);
        }
        if (! PublicAddress::looksRight($url)) {
            throw ValidationException::withMessages(['url' => __('core:integrations.address_bad')]);
        }
        $secret = Str::random(43);
        $webhook = Webhook::query()->create(['name' => $name, 'url' => $url, 'secret' => $secret, 'events' => array_values(array_unique($events)), 'active' => true, 'failures' => 0]);
        $this->audit->record('webhooks.created', $webhook, ['name' => $name, 'host' => parse_url($url, PHP_URL_HOST), 'events' => $webhook->events], $actor);

        return ['webhook' => $webhook, 'secret' => $secret];
    }

    public function switch(Webhook $webhook, bool $on, User $actor): void
    {
        $webhook->update(['active' => $on, 'failures' => 0]);
        $this->audit->record($on ? 'webhooks.switched_on' : 'webhooks.switched_off', $webhook, ['name' => $webhook->name], $actor);
    }

    public function delete(Webhook $webhook, User $actor): void
    {
        $this->audit->record('webhooks.deleted', $webhook, ['name' => $webhook->name], $actor);
        $webhook->delete();
    }

    /** A call that only says hello. */
    public function try(Webhook $webhook): void
    {
        $this->queue($webhook, 'ping', ['item' => null, 'project' => null, 'actor' => null, 'details' => (object) []]);
    }

    public function happened(Happened $happened): void
    {
        $module = explode('.', $happened->trigger)[0];
        $listening = $this->listening($happened->trigger);
        if ($listening->isEmpty() || isset(self::own()[$module])) {
            return;
        }
        $source = $this->automations->source($module);
        $data = [
            'item' => $happened->itemId === null ? null : ['id' => $happened->itemId, 'url' => $source?->link($happened->itemId)],
            'project' => $happened->projectId,
            'actor' => $happened->actorId,
            'details' => (object) $happened->facts,
        ];
        foreach ($listening as $webhook) {
            $this->queue($webhook, $happened->trigger, $data);
        }
    }

    /**
     * An event of a module that says itself what is sent.
     *
     * @param  array{item: array{id: string, url: string|null}|null, project: string|null, actor: string|null, details: array<string, string>}  $data
     */
    public function tell(string $event, array $data): void
    {
        foreach ($this->listening($event) as $webhook) {
            $this->queue($webhook, $event, $data);
        }
    }

    /** Calls of an event that name this in their body are kept no longer, and not made if they still wait. */
    public function forget(string $event, string $id): void
    {
        // The database cannot search in what is kept encrypted.
        foreach (WebhookCall::query()->where('event', $event)->lazyById(200) as $call) {
            try {
                $names = str_contains($call->body, "\"{$id}\"");
            } catch (DecryptException) {
                // No key opens it any more: it can never be made, and may hold the text.
                $names = true;
            }
            if ($names) {
                $call->delete();
            }
        }
    }

    /** @return bool whether the receiver took it */
    public function send(WebhookCall $call, Webhook $webhook): bool
    {
        $time = (string) now()->getTimestamp();
        $status = null;
        try {
            $client = $this->addresses->client($webhook->url);
            if ($client !== null) {
                $status = $client->withOptions(['sink' => Chat::body(Chat::LONG_ANSWER)])->withHeaders(['X-Signature' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$call->body}", $webhook->secret), 'X-Event' => $call->event, 'X-Call' => $call->id])
                    ->withBody($call->body, 'application/json')->post($webhook->url)->status();
            }
        } catch (Throwable) {
            // Not reached: the same as no answer.
        }
        $sent = $status !== null && $status >= 200 && $status < 300;
        $call->update(['attempts' => $call->attempts + 1, 'answer' => $status, 'status' => $sent ? 'sent' : 'waiting']);
        if ($sent && $webhook->failures > 0) {
            $webhook->update(['failures' => 0]);
        }

        return $sent;
    }

    public function givenUp(WebhookCall $call, Webhook $webhook): void
    {
        $call->update(['status' => 'failed']);
        $webhook->increment('failures');
        if ($webhook->active && $webhook->failures >= self::PATIENCE) {
            $webhook->update(['active' => false]);
            $this->audit->record('webhooks.switched_off', $webhook, ['name' => $webhook->name, 'why' => 'failures']);
        }
    }

    public function prune(): int
    {
        $deleted = WebhookCall::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        return is_int($deleted) ? $deleted : 0;
    }

    /** @return Collection<int, Webhook> */
    private function listening(string $event): Collection
    {
        return Webhook::query()->where('active', true)->get()->filter(fn (Webhook $w): bool => in_array($event, $w->events, true));
    }

    /** @return array<string, WebhookEvents> by module, of those that are on */
    private static function own(): array
    {
        $found = [];
        foreach (app()->tagged(WebhookEvents::TAG) as $source) {
            if ($source instanceof WebhookEvents && app(TenantModules::class)->isEnabled($source->module())) {
                $found[$source->module()] = $source;
            }
        }

        return $found;
    }

    /** @param  array<string, mixed>  $data */
    private function queue(Webhook $webhook, string $event, array $data): void
    {
        $body = json_encode(['event' => $event, 'at' => now()->toIso8601ZuluString(), ...$data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $call = WebhookCall::query()->create(['webhook_id' => $webhook->id, 'event' => $event, 'body' => $body, 'status' => 'waiting', 'attempts' => 0]);
        CallWebhook::dispatch((string) $this->tenant->id(), $call->id)->afterCommit();
    }
}
