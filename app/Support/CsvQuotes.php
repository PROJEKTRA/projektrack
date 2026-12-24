<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

/**
 * A quote left open in a CSV file takes the rows after it into one cell without a word, so a file is
 * looked through before its rows are read.
 */
final class CsvQuotes
{
    /** The line of the text with a quote that opens a cell and is not closed at the end of it; null when there is none. */
    public static function open(string $content, string $delimiter): ?int
    {
        $blank = $delimiter === "\t" ? ' ' : " \t";
        $end = [$delimiter, "\r", "\n", ''];
        for ($at = 0; ($open = strpos($content, '"', $at)) !== false; $at = $close + 1) {
            $close = $open;
            $before = rtrim(substr($content, $at, $open - $at), $blank);
            // Only the first sign of a cell opens it: 5" is a plain text.
            if ($before === '' ? $at > 0 && ! in_array($content[$at - 1], $end, true) : ! in_array($before[-1], $end, true)) {
                continue;
            }
            do {
                $close = strpos($content, '"', $close + 1);
                $twice = $close !== false && ($content[$close + 1] ?? '') === '"';
                $close = $twice ? $close + 1 : $close;
            } while ($twice);
            if ($close === false || ! in_array($content[$close + 1 + strspn($content, $blank, $close + 1)] ?? '', $end, true)) {
                return substr_count($content, "\n", 0, $open) + 1;
            }
        }

        return null;
    }
}
