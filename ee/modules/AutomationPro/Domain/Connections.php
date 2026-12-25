<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Automation\Happened;
use App\Integrations\Chat;
use App\Models\User;
use App\Support\PublicAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Webhooks of rules (PRD-AUTO-01, PRD-AUTO-03).
 */
final class Connections
{
    private const int MAX = 50;

    /** Calls of one connection, from wherever they come. */
    private const int CALLS_PER_MINUTE = 60;

    /** Seconds a signature is good for, before and after. */
    private const int SIGNED_FOR = 300;

    /** What a caller may send, with its limit. Everything else is not looked at. */
    public const array FIELDS = ['title' => 255, 'text' => 5000, 'from' => 255, 'link' => 500];

    public function __construct(private readonly PublicAddress $addresses, private readonly AuditLog $audit) {}

    /** @return array{connection: Connection, secret: string, key: string|null} secrets are shown once; the key signs calls to us */
    public function create(string $name, string $direction, ?string $url, User $actor, bool $signed = false): array
    {
        if (Connection::query()->count() >= self::MAX) {
            throw ValidationException::withMessages(['name' => __('automation_pro:errors.many', ['limit' => self::MAX])]);
        }
        if ($direction === 'out' && ! PublicAddress::looksRight((string) $url)) {
            throw ValidationException::withMessages(['url' => __('automation_pro:errors.url')]);
        }
        $secret = Str::random(43);
        $key = $direction === 'in' && $signed ? Str::random(43) : null;
        $connection = Connection::query()->create(['name' => $name, 'direction' => $direction, ...($direction === 'out' ? ['url' => $url, 'secret' => $secret] : ['token' => hash('sha256', $secret), 'secret' => $key])]);
        $this->audit->record('automation_pro.connection_created', $connection, ['name' => $name, 'direction' => $direction, 'host' => $url === null ? null : parse_url($url, PHP_URL_HOST), 'signed' => $key !== null], $actor);

        return ['connection' => $connection, 'secret' => $direction === 'in' ? route('automation_pro.hook', $secret) : $secret, 'key' => $key];
    }

    public function delete(Connection $connection, User $actor): void
    {
        $this->audit->record('automation_pro.connection_deleted', $connection, ['name' => $connection->name], $actor);
        $connection->delete();
    }

    /** @return list<array{value: string, text: string}> */
    public function choices(string $direction): array
    {
        return array_values(Connection::query()->where('direction', $direction)->orderBy('name')->get()->map(fn (Connection $c): array => ['value' => $c->id, 'text' => $c->name])->all());
    }

    /**
     * The signature is the HMAC-SHA256 of "<time>.<body>" with the secret of
     * the connection, so the receiver knows who sent it and when.
     *
     * @param  array<string, mixed>  $data
     */
    public function send(Connection $connection, array $data): void
    {
        $body = (string) json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $time = (string) now()->getTimestamp();
        $url = (string) $connection->url;
        $refuse = fn (string $why): ValidationException => ValidationException::withMessages(['target' => __("automation_pro:errors.{$why}", ['name' => $connection->name])]);
        $client = $this->addresses->client($url) ?? throw $refuse('address');
        try {
            $response = $client->withOptions(['sink' => Chat::body(Chat::LONG_ANSWER)])->withHeaders(['X-Signature' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", (string) $connection->secret)])->withBody($body, 'application/json')->post($url);
        } catch (Throwable) {
            // The message of the client can hold the address.
            throw $refuse('unreachable');
        }
        if (! $response->successful()) {
            throw ValidationException::withMessages(['target' => __('automation_pro:errors.answer', ['name' => $connection->name, 'status' => $response->status()])]);
        }
        $connection->update(['used_at' => now()]);
    }

    /**
     * Somebody called. Only texts are taken, cut to their limits; what they
     * say is data for the steps of a rule and nothing more.
     *
     * @param  string  $body  as sent, what a signature is about
     * @param  array<array-key, mixed>  $data
     */
    public function called(string $token, array $data, string $body, string $signature): bool
    {
        $connection = Connection::query()->where('direction', 'in')->where('token', hash('sha256', $token))->first();
        // A call without its signature looks like one to nowhere.
        if ($connection === null) {
            return false;
        }
        if ($connection->secret !== null && ! $this->signed($connection, $body, $signature)) {
            $this->note($connection, 'refused');

            return false;
        }
        abort_unless(RateLimiter::attempt("automation-hook:{$connection->id}", self::CALLS_PER_MINUTE, fn (): bool => true) === true, 429);
        // The same signed call counts once, after the limit: one that was turned away may come again.
        if ($connection->secret !== null && ! Cache::add("automation-hook:{$connection->id}:".hash('sha256', $signature), true, 2 * self::SIGNED_FOR + 60)) {
            return true;
        }
        $values = [];
        foreach (self::FIELDS as $field => $limit) {
            $value = $data[$field] ?? '';
            $text = is_scalar($value) ? mb_scrub((string) $value) : '';
            $values["hook.{$field}"] = trim(mb_substr((string) preg_replace('/[^\P{C}\n\t]/u', '', $text), 0, $limit));
        }
        $connection->update(['used_at' => now()]);
        $this->note($connection, 'called');
        event(new Happened('automation_pro.webhook', null, null, null, ['hook' => $connection->id], $values));

        return true;
    }

    /** One audit entry for each hour, not for each call: enough to see since when somebody has the address. */
    private function note(Connection $connection, string $what): void
    {
        if (Cache::add("automation-hook-{$what}:{$connection->id}", true, 3600)) {
            $this->audit->record("automation_pro.hook_{$what}", $connection, ['connection' => $connection->name, 'signed' => $connection->secret !== null]);
        }
    }

    /** The same signature as for what we send. */
    private function signed(Connection $connection, string $body, string $signature): bool
    {
        return preg_match('/^t=(\d{1,12}),v1=([a-f0-9]{64})\z/', $signature, $m) === 1
            && abs(now()->getTimestamp() - (int) $m[1]) <= self::SIGNED_FOR
            && hash_equals(hash_hmac('sha256', "{$m[1]}.{$body}", (string) $connection->secret), $m[2]);
    }
}
