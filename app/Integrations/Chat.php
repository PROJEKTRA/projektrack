<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Messages to the chat tool of the company through its incoming webhook
 * address (BL-064). Off until an administrator adds the address: without it
 * nothing is queued and no call is made. This is a channel to one shared room,
 * not to persons, so notices to persons (security, approvals) never use it.
 *
 * The address is a secret (it carries the key to the room): kept encrypted,
 * never shown again, never in the queue, a log or the audit log; only its host
 * is. Calls go through PublicAddress: https, a public machine, no redirects.
 */
final class Chat
{
    /** Characters of one message; the rest is cut. */
    public const int MAX_TEXT = 1000;

    /** Messages a company can queue in one window; the rest is held back, so no rule can flood the room. */
    private const int MAX_PER_WINDOW = 30;

    private const int WINDOW_SECONDS = 600;

    /** Bytes of an answer that are read; more ends the call. */
    private const int MAX_ANSWER = 16384;

    /** Of a system a webhook or a rule sends to: some answer with a whole page. */
    public const int LONG_ANSWER = 1048576;

    public function __construct(private readonly PublicAddress $addresses, private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

    public function enabled(): bool
    {
        return ChatWebhook::query()->exists();
    }

    /** The host of the address, the only part that is shown. */
    public function host(): ?string
    {
        $host = ChatWebhook::query()->value('host');

        return is_string($host) ? $host : null;
    }

    public function set(string $url, User $actor): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (strlen($url) > 500 || strlen($host) > 253 || ! PublicAddress::looksRight($url)) {
            throw ValidationException::withMessages(['url' => __('core:integrations.address_bad')]);
        }
        $webhook = ChatWebhook::query()->first() ?? new ChatWebhook;
        $webhook->fill(['url' => $url, 'host' => $host])->save();
        $this->audit->record('chat.address_set', $webhook, ['host' => $host], $actor);
    }

    public function remove(User $actor): void
    {
        $webhook = ChatWebhook::query()->first();
        if ($webhook === null) {
            return;
        }
        $this->audit->record('chat.address_removed', $webhook, ['host' => $webhook->host], $actor);
        $webhook->delete();
    }

    /**
     * Queues a message; false when there is no address, nothing to say or too many in the last minutes.
     * Failures show later in the log, never to whoever caused the message.
     */
    public function post(string $text): bool
    {
        $text = self::clean($text);
        if ($text === '' || ! $this->enabled()) {
            return false;
        }
        $key = 'chat-post:'.$this->tenant->id();
        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_WINDOW)) {
            return false;
        }
        RateLimiter::hit($key, self::WINDOW_SECONDS);
        PostChatMessage::dispatch((string) $this->tenant->id(), $text)->afterCommit();

        return true;
    }

    /** Sends a fixed message now, so the administrator sees whether it arrives. */
    public function test(User $actor): bool
    {
        if (! $this->enabled()) {
            return false;
        }
        $sent = $this->deliver(self::clean((string) __('core:integrations.chat.test_message')));
        $this->audit->record('chat.tested', null, ['host' => $this->host(), 'delivered' => $sent], $actor);

        return $sent;
    }

    /** Takes the message to the chat tool; never throws, logs the host and the status only. */
    public function deliver(string $text): bool
    {
        $webhook = ChatWebhook::query()->first();
        if ($webhook === null) {
            return false;
        }
        $status = null;
        try {
            $client = $this->addresses->client($webhook->url, 5);
            if ($client !== null) {
                $status = $client->withOptions(['sink' => self::body()])->asJson()->post($webhook->url, ['text' => $text, 'content' => $text])->status();
            }
        } catch (Throwable) {
            // Not reached: the same as no answer. The message of the client can hold the address.
        }
        $sent = $status !== null && $status >= 200 && $status < 300;
        if (! $sent) {
            Log::warning('Chat message not delivered', ['host' => $webhook->host, 'status' => $status]);
        }

        return $sent;
    }

    /**
     * Takes the answer of the chat tool and drops it: the body is never looked at.
     * A longer one than is read ends the call (curl fails writing), so a hostile answer cannot fill the memory.
     */
    public static function body(int $most = self::MAX_ANSWER): FnStream
    {
        $got = 0;

        return FnStream::decorate(Utils::streamFor(''), ['write' => static function (string $chunk) use (&$got, $most): int {
            $got += strlen($chunk);

            return $got > $most ? 0 : strlen($chunk);
        }]);
    }

    /**
     * Text only: no control characters, cut to the limit, and no markup the
     * chat tool would act on: markdown signs get a backslash, the signs of
     * links and mentions (&, <, >) are written as entities, and an @ before a
     * name is broken so that nobody is pinged (@channel, @here, @everyone).
     */
    public static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/[^\P{C}\n]/u', '', mb_scrub($text)));
        $text = mb_substr($text, 0, self::MAX_TEXT);
        $text = strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
        $text = (string) preg_replace('/([\\\\`*_~\[\]#|])/u', '\\\\$1', $text);

        return (string) preg_replace('/@(?=[\p{L}\p{N}_])/u', "@\u{200B}", $text);
    }
}
