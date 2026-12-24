<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Support\CsvQuotes;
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
        $line = CsvQuotes::open($content, $delimiter);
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
}
