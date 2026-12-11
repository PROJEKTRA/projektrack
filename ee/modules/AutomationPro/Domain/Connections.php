<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Automation\Happened;
use App\Models\User;
use App\Support\PublicAddress;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Webhooks of rules (PRD-AUTO-01, PRD-AUTO-03).
 */
final class Connections
{
    private const int MAX = 50;

    /** What a caller may send, with its limit. Everything else is not looked at. */
    public const array FIELDS = ['title' => 255, 'text' => 5000, 'from' => 255, 'link' => 500];

    public function __construct(private readonly PublicAddress $addresses, private readonly AuditLog $audit) {}

    /** @return array{connection: Connection, secret: string} the secret is shown once */
    public function create(string $name, string $direction, ?string $url, User $actor): array
    {
        if (Connection::query()->count() >= self::MAX) {
            throw ValidationException::withMessages(['name' => __('automation_pro:errors.many', ['limit' => self::MAX])]);
        }
        if ($direction === 'out' && ! PublicAddress::looksRight((string) $url)) {
            throw ValidationException::withMessages(['url' => __('automation_pro:errors.url')]);
        }
        $secret = Str::random(43);
        $connection = Connection::query()->create(['name' => $name, 'direction' => $direction, ...($direction === 'out' ? ['url' => $url, 'secret' => $secret] : ['token' => hash('sha256', $secret)])]);
        $this->audit->record('automation_pro.connection_created', $connection, ['name' => $name, 'direction' => $direction, 'host' => $url === null ? null : parse_url($url, PHP_URL_HOST)], $actor);

        return ['connection' => $connection, 'secret' => $direction === 'in' ? route('automation_pro.hook', $secret) : $secret];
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
            $response = $client->withHeaders(['X-Signature' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", (string) $connection->secret)])->withBody($body, 'application/json')->post($url);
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
     * @param  array<array-key, mixed>  $data
     */
    public function called(string $token, array $data): bool
    {
        $connection = Connection::query()->where('direction', 'in')->where('token', hash('sha256', $token))->first();
        if ($connection === null) {
            return false;
        }
        $values = [];
        foreach (self::FIELDS as $field => $limit) {
            $value = $data[$field] ?? '';
            $text = is_scalar($value) ? mb_scrub((string) $value) : '';
            $values["hook.{$field}"] = trim(mb_substr((string) preg_replace('/[^\P{C}\n\t]/u', '', $text), 0, $limit));
        }
        $connection->update(['used_at' => now()]);
        event(new Happened('automation_pro.webhook', null, null, null, ['hook' => $connection->id], $values));

        return true;
    }
}
