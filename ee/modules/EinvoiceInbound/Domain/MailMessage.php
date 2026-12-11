<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

/**
 * Sender, subject and the XML and PDF files of a mail (RFC 2045 to 2047, 2231).
 * Everything else in it is left alone. Nothing here is trusted: depth, number
 * of parts and files have limits, and the sender is only what the mail claims.
 */
final readonly class MailMessage
{
    private const int MAX_PARTS = 100;

    private const int MAX_FILES = 10;

    private const int MAX_DEPTH = 4;

    /** Bytes of all parts together: a part inside others counts with each of them. */
    private const int MAX_BYTES = 48 * 1024 * 1024;

    private const array KNOWN = ['application/pdf' => 'pdf', 'application/xml' => 'xml', 'text/xml' => 'xml'];

    /** @param list<array{name: string, content: string}> $files */
    private function __construct(public string $sender, public string $subject, public array $files) {}

    public static function read(string $raw): self
    {
        $files = [];
        $parts = 0;
        $left = self::MAX_BYTES;
        [$headers] = self::split($raw);
        self::walk($raw, 0, $parts, $left, $files);

        return new self(self::text($headers['from'] ?? ''), self::text($headers['subject'] ?? ''), $files);
    }

    /** @param list<array{name: string, content: string}> $files */
    private static function walk(string $part, int $depth, int &$parts, int &$left, array &$files): void
    {
        $left -= strlen($part);
        if ($depth > self::MAX_DEPTH || $left < 0 || ++$parts > self::MAX_PARTS || count($files) >= self::MAX_FILES) {
            return;
        }
        [$headers, $body] = self::split($part);
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? 'text/plain')[0]));
        if (str_starts_with($type, 'multipart/')) {
            $boundary = self::parameter($headers['content-type'] ?? '', 'boundary');
            if ($boundary !== '') {
                // Before the first and after the last boundary stands nothing for a program.
                $pieces = explode("\n--{$boundary}", "\n".$body, self::MAX_PARTS + 2);
                foreach (array_slice($pieces, 1) as $piece) {
                    if (str_starts_with($piece, '--')) {
                        break;
                    }
                    // Without the rest of the boundary line before it and the line break that belongs to the next one.
                    self::walk((string) preg_replace('/^[ \t]*\r?\n/', '', str_ends_with($piece, "\r") ? substr($piece, 0, -1) : $piece), $depth + 1, $parts, $left, $files);
                }
            }

            return;
        }
        $content = self::decoded($body, $headers['content-transfer-encoding'] ?? '');
        if ($type === 'message/rfc822') {
            self::walk($content, $depth + 1, $parts, $left, $files);

            return;
        }
        $name = self::parameter($headers['content-disposition'] ?? '', 'filename');
        $name = self::text($name !== '' ? $name : self::parameter($headers['content-type'] ?? '', 'name'));
        $ending = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($ending, self::KNOWN, true) && isset(self::KNOWN[$type])) {
            $ending = self::KNOWN[$type];
            $name = ($name !== '' ? $name : 'invoice').'.'.$ending;
        }
        if (in_array($ending, self::KNOWN, true)) {
            $files[] = ['name' => $name, 'content' => $content];
        }
    }

    /** @return array{array<string, string>, string} the first header of each name in lower case, and the body */
    private static function split(string $part): array
    {
        if (preg_match('/\A\r?\n/', $part, $m) === 1) {
            return [[], substr($part, strlen($m[0]))];
        }
        $found = preg_match('/\r?\n\r?\n/', $part, $m, PREG_OFFSET_CAPTURE) === 1;
        $end = $found ? $m[0][1] : strlen($part);
        $headers = [];
        $block = (string) preg_replace('/\r?\n[ \t]+/', ' ', substr($part, 0, min($end, 262_144)));
        foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
            $pair = explode(':', $line, 2);
            $headers[strtolower(trim($pair[0]))] ??= trim($pair[1] ?? '');
        }

        return [$headers, $found ? substr($part, $end + strlen($m[0][0])) : ''];
    }

    private static function decoded(string $body, string $encoding): string
    {
        return match (strtolower(trim($encoding))) {
            'base64' => (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    /** A parameter of a header, also in pieces or with a character set (RFC 2231). */
    private static function parameter(string $header, string $name): string
    {
        preg_match_all('/;\s*'.$name.'(?:\*(\d{1,2}))?(\*)?\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]*))/i', $header, $found, PREG_SET_ORDER);
        $pieces = [];
        foreach ($found as $m) {
            $value = ($m[4] ?? '') !== '' ? $m[4] : stripslashes($m[3]);
            $pieces[(int) $m[1]] = [$m[2] === '*', $value];
        }
        ksort($pieces);
        $charset = 'utf-8';
        $text = '';
        foreach ($pieces as [$encoded, $value]) {
            if ($encoded) {
                if ($text === '' && preg_match("/^([^']*)'[^']*'(.*)$/s", $value, $m) === 1) {
                    [$charset, $value] = [strtolower($m[1]), $m[2]];
                }
                $value = rawurldecode($value);
            }
            $text .= $value;
        }
        $known = in_array($charset, array_map(strtolower(...), mb_list_encodings()), true);

        return $known && $charset !== 'utf-8' ? (string) mb_convert_encoding($text, 'UTF-8', $charset) : $text;
    }

    /** Readable text of a header: encoded words decoded, no control characters, at most 191 characters. */
    private static function text(string $value): string
    {
        // Only encoded words: plain UTF-8 would lose its letters here.
        $decoded = str_contains($value, '=?') ? @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : $value;

        return mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', mb_scrub($decoded === false ? $value : $decoded, 'UTF-8'))), 0, 191);
    }
}
