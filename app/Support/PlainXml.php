<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Generator;
use LibXMLError;
use RuntimeException;
use XMLReader;

/** Reads XML from a file somebody sent, one node after the other, so that it costs time and memory only by its length. */
final class PlainXml
{
    /** Of one element. Each is compared with all others, so many take minutes. */
    private const int MAX_ATTRIBUTES = 100;

    /** Of a whole part, for the same reason; an office file has some thirty, and two for each bar drawn in a cell. */
    private const int MAX_NAMESPACES = 500;

    /**
     * Whether it is UTF-8 without definitions of its own words and without more attributes or namespaces than any
     * office program writes. What could be understood in two ways is not plain.
     */
    public static function is(string $xml): bool
    {
        // The first line may say nothing but this: with other letters named anywhere in it the rest would mean something else.
        if (preg_match('/\A(\xEF\xBB\xBF)?(<\?xml\s++version\s*+=\s*+(["\'])1\.\d\3(\s++encoding\s*+=\s*+(["\'])UTF-8\5)?(\s++standalone\s*+=\s*+(["\'])(yes|no)\7)?\s*+\?>)?\s*+<(?!\?xml\s)/i', $xml) !== 1
            || str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false
            || substr_count($xml, 'xmlns') > self::MAX_NAMESPACES) {
            return false;
        }
        for ($at = 0; $at !== false; $at = $next) {
            $next = strpos($xml, '<', $at + 1);
            $length = ($next === false ? strlen($xml) : $next) - $at;
            if ($length > self::MAX_ATTRIBUTES * 4 && preg_match_all('/=\s*["\']/', substr($xml, $at, $length)) > self::MAX_ATTRIBUTES) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return Generator<int, XMLReader> the reader itself, standing at one node after the other
     *
     * @throws RuntimeException when it is not plain or ends before its end
     */
    public static function nodes(string $xml): Generator
    {
        if (! self::is($xml)) {
            throw new RuntimeException('This is no plain XML.');
        }
        $errors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $reader = XMLReader::fromString($xml, flags: LIBXML_NONET);
            while (@$reader->read()) {
                yield $reader;
            }
            if (array_any(libxml_get_errors(), fn (LibXMLError $e): bool => $e->level === LIBXML_ERR_FATAL)) {
                throw new RuntimeException('The XML is damaged.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }
}
