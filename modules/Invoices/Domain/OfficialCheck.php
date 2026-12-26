<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks the validator the operator runs beside Projektrack whether an e-invoice
 * keeps the official rules (S-1838, ADR-0008). Off without an address in the
 * settings of the server; the invoice goes to that address and to no other.
 *
 * @phpstan-type Message array{code: string, text: string}
 * @phpstan-type Result array{state: 'off'|'passed'|'failed'|'unavailable', errors: list<Message>, hints: list<Message>}
 */
final readonly class OfficialCheck
{
    public const int SECONDS = 10;

    /** A report of the validator repeats the invoice; far more than this is something else. */
    private const int MAX_BYTES = 10 * 1024 * 1024;

    private const int MAX_MESSAGES = 20;

    public function on(): bool
    {
        return $this->url() !== '';
    }

    /** @return Result */
    public function check(string $xml): array
    {
        if (! $this->on()) {
            return ['state' => 'off', 'errors' => [], 'hints' => []];
        }
        $none = ['state' => 'unavailable', 'errors' => [], 'hints' => []];
        try {
            $answer = $this->client(self::SECONDS)?->withBody($xml, 'application/xml')->post($this->url());
        } catch (Throwable) {
            return $none;
        }
        // 200 accepts the document, 406 refuses it; everything else is about the service, not about the invoice.
        if ($answer === null || ! in_array($answer->status(), [200, 406], true)) {
            return $none;
        }
        $report = self::document($answer->body());
        if ($report === null || $report->documentElement?->localName !== 'report') {
            return $none;
        }
        $errors = $hints = [];
        foreach ((new DOMXPath($report))->query('//*[local-name()="message"]') ?: [] as $message) {
            if (! $message instanceof DOMElement || ! in_array($level = $message->getAttribute('level'), ['error', 'warning'], true)) {
                continue;
            }
            $said = ['code' => mb_substr($message->getAttribute('code'), 0, 60), 'text' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $message->textContent)), 0, 300)];
            // An accepted document has no errors, whatever a single rule says.
            if ($level === 'error' && $answer->status() === 406) {
                $errors[] = $said;
            } else {
                $hints[] = $said;
            }
        }
        // Refused without a word: no rules for this kind of document.
        if ($answer->status() === 406 && $errors === []) {
            $errors[] = ['code' => '', 'text' => ''];
        }

        return ['state' => $answer->status() === 200 ? 'passed' : 'failed', 'errors' => array_slice($errors, 0, self::MAX_MESSAGES), 'hints' => array_slice($hints, 0, self::MAX_MESSAGES)];
    }

    /** Whether the service says that it is ready, for the system check. */
    public function answers(): bool
    {
        try {
            $answer = $this->client(3)?->get(rtrim($this->url(), '/').'/server/health');
        } catch (Throwable) {
            return false;
        }

        return $answer !== null && $answer->status() === 200 && self::document($answer->body()) !== null;
    }

    private function url(): string
    {
        $url = config('projektrack.einvoice_check_url');

        return is_string($url) ? trim($url) : '';
    }

    /** Null when the setting is no address of a web service. */
    private function client(int $seconds): ?PendingRequest
    {
        if (! in_array(parse_url($this->url(), PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        // Neither a redirect nor a proxy of the server may take the invoice elsewhere.
        return Http::timeout($seconds)->connectTimeout(3)->withoutRedirecting()->withOptions(['proxy' => '']);
    }

    private static function document(string $body): ?DOMDocument
    {
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return null;
        }
        $doc = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return $ok ? $doc : null;
    }
}
