<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reads a list of clients from a CSV file (S-1753): the headings and the cells as text. Which column
 * holds what is chosen by the person, what a cell may say is checked by the rules of the form.
 */
final class CompanyCsv
{
    public const int MAX_ROWS = 500;

    public const int MAX_KILOBYTES = 2048;

    public const int MAX_COLUMNS = 60;

    /**
     * The rows by their number as a spreadsheet shows it (the heading is row 1). A row with more cells
     * than the heading is null. A file that cannot be read as a whole is refused.
     *
     * @return array{columns: list<string>, rows: array<int, list<string>|null>}
     *
     * @throws ValidationException
     */
    public static function read(string $content): array
    {
        $refuse = fn (string $why, int $number = 0) => throw ValidationException::withMessages(['file' => __("crm:import.error.{$why}", ['max' => $number, 'line' => $number])]);
        if (str_contains($content, "\0")) {
            $refuse('not_csv');
        }
        if (! mb_check_encoding($content, 'UTF-8')) {
            $refuse('encoding');
        }
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $first = strtok($content, "\n") ?: '';
        $delimiter = ';';
        foreach ([',', "\t"] as $candidate) {
            if (substr_count($first, $candidate) > substr_count($first, $delimiter)) {
                $delimiter = $candidate;
            }
        }
        // A small file of separators alone would take millions of cells and the memory with them.
        if (substr_count($content, $delimiter) > self::MAX_COLUMNS * self::MAX_ROWS) {
            $refuse('not_csv');
        }
        // A quote left open would take the rows after it into one cell without a word.
        $line = self::openQuote($content, $delimiter);
        if ($line !== null) {
            $refuse('quote', $line);
        }
        $stream = fopen('php://temp', 'r+') ?: $refuse('not_csv');
        fwrite($stream, $content);
        rewind($stream);
        // An export marks a text that would run as a formula in a spreadsheet; the mark is no part of it.
        $clean = fn (?string $cell): string => Str::trim((string) preg_replace('/^\'(?=[=+\-@\t\r\n])/', '', (string) $cell));
        $columns = array_map($clean, fgetcsv($stream, 0, $delimiter, '"', '') ?: []);
        // Spreadsheets like to add empty columns at the end.
        while ($columns !== [] && end($columns) === '') {
            array_pop($columns);
        }
        if ($columns === [] || count($columns) > self::MAX_COLUMNS) {
            fclose($stream);
            $refuse($columns === [] ? 'empty' : 'too_many_columns', self::MAX_COLUMNS);
        }
        $rows = [];
        for ($number = 2; ($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false; $number++) {
            $cells = array_map($clean, $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            if (count($rows) === self::MAX_ROWS) {
                fclose($stream);
                $refuse('too_many', self::MAX_ROWS);
            }
            $rows[$number] = implode('', array_slice($cells, count($columns))) !== '' ? null : array_slice($cells, 0, count($columns));
        }
        fclose($stream);
        if ($rows === []) {
            $refuse('empty');
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /** The line of the text with a quote that opens a cell and is not closed at the end of it; null when there is none. */
    private static function openQuote(string $content, string $delimiter): ?int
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
