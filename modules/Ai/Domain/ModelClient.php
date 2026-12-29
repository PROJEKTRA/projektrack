<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Domain;

use App\Support\PublicAddress;
use App\Tenancy\PlanLimit;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Speaks the two interfaces models are offered with: chat completions, also
 * spoken by self-hosted servers, and messages. Everything that differs
 * between providers stays in this class.
 */
class ModelClient
{
    private const int SECONDS = 60;

    /** Bytes of an answer that are read; more ends the call. */
    private const int MAX_ANSWER = 1048576;

    /** Enough for a quote with many lines, and for models that think before they answer. */
    /** The longest answer asked for. */
    public const int MAX_TOKENS = 8000;

    public function __construct(private readonly PublicAddress $public) {}

    /** Whether a company may enter this address. */
    public static function allows(string $url): bool
    {
        return PublicAddress::looksRight($url) || self::internal($url);
    }

    /**
     * @param  string|null  $picture  a JPEG beside the text
     * @return array{text: string, in: int, out: int}
     *
     * @throws ModelFailed
     */
    public function complete(Provider $provider, string $system, string $input, ?string $picture = null): array
    {
        $content = $picture === null ? $input : [
            $provider->kind === 'messages'
                ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($picture)]]
                : ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($picture)]],
            ['type' => 'text', 'text' => $input],
        ];
        $client = self::internal($provider->url) ? Http::timeout(self::SECONDS)->connectTimeout(5)->withoutRedirecting() : $this->public->client($provider->url, self::SECONDS);
        if (! $client instanceof PendingRequest) {
            throw new ModelFailed('address');
        }
        $sent = 0;
        $client = $client->withOptions(['sink' => self::body(), 'on_stats' => function (TransferStats $stats) use (&$sent): void {
            $sent = $stats->getHandlerStat('size_upload') ?? 0;
        }]);
        $base = rtrim($provider->url, '/');
        $key = $provider->api_key;
        try {
            $response = $provider->kind === 'messages'
                ? $client->withHeaders(['anthropic-version' => '2023-06-01', ...($key === null ? [] : ['x-api-key' => $key])])
                    ->post("{$base}/messages", ['model' => $provider->model, 'max_tokens' => self::MAX_TOKENS, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $content]]])
                : ($key === null ? $client : $client->withToken($key))
                    ->post("{$base}/chat/completions", ['model' => $provider->model, 'max_completion_tokens' => self::MAX_TOKENS, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $content]]]);
        } catch (ConnectionException|RequestException|TransferException) {
            throw new ModelFailed('unreachable', charged: $sent > 0);
        }
        if (! $response->successful()) {
            // What the provider says can repeat what was sent, so it goes neither to the screen nor to a log.
            throw new ModelFailed(match (true) {
                in_array($response->status(), [401, 403], true) => 'key',
                $response->status() === 404 => 'model',
                $response->status() === 429 => 'busy',
                // A model for text only refuses the form of the request.
                $picture !== null && in_array($response->status(), [400, 415, 422], true) => 'pictures',
                default => 'status',
            });
        }

        return $provider->kind === 'messages' ? self::messages($response) : self::chat($response);
    }

    /** Keeps the answer up to a length: a longer one ends the call, so it cannot fill the memory (AUT-7). */
    public static function body(): FnStream
    {
        $kept = Utils::streamFor('');
        $got = 0;

        return FnStream::decorate($kept, ['write' => static function (string $chunk) use ($kept, &$got): int {
            $got += strlen($chunk);

            return $got > self::MAX_ANSWER ? 0 : $kept->write($chunk);
        }]);
    }

    /** @return array{text: string, in: int, out: int} */
    private static function messages(Response $response): array
    {
        $text = '';
        foreach ((array) $response->json('content') as $part) {
            if (is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return self::answer($text, $response->json('usage.input_tokens'), $response->json('usage.output_tokens'), $response->json('stop_reason') === 'max_tokens');
    }

    /** @return array{text: string, in: int, out: int} */
    private static function chat(Response $response): array
    {
        $text = $response->json('choices.0.message.content');

        return self::answer(is_string($text) ? $text : '', $response->json('usage.prompt_tokens'), $response->json('usage.completion_tokens'), $response->json('choices.0.finish_reason') === 'length');
    }

    /** @return array{text: string, in: int, out: int} */
    private static function answer(string $text, mixed $in, mixed $out, bool $cut): array
    {
        $in = is_int($in) && $in > 0 ? $in : 0;
        $out = is_int($out) && $out > 0 ? $out : 0;
        // Paid for all the same.
        if ($cut || trim($text) === '') {
            throw new ModelFailed($cut ? 'cut' : 'empty', $in, $out);
        }

        return ['text' => trim($text), 'in' => $in, 'out' => $out];
    }

    /** One of the servers in the own network the operator named; not for companies nobody knows (S-1776). */
    private static function internal(string $url): bool
    {
        if (app(PlanLimit::class)->free()) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array("{$parts['scheme']}://{$parts['host']}".(isset($parts['port']) ? ":{$parts['port']}" : ''), config()->array('ai.internal_origins'), true);
    }
}
