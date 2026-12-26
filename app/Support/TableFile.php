<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads a list from a CSV file (S-1753) or the first sheet of an XLSX file (S-1795): the headings and the
 * cells as text. What a column holds and what a cell may say is the matter of whoever asked for the list.
 */
final class TableFile
{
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
    public static function read(string $content, int $maxRows): array
    {
        $refuse = fn (string $why, int $number = 0) => throw ValidationException::withMessages(['file' => __("core:table.{$why}", ['max' => $number, 'line' => $number])]);
        if (str_starts_with($content, "PK\x03\x04")) {
            return self::list(self::sheet($content, $refuse), $maxRows, $refuse);
        }
        if (str_contains($content, "\0")) {
            $refuse('not_table');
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
        if (substr_count($content, $delimiter) > self::MAX_COLUMNS * $maxRows) {
            $refuse('not_table');
        }
        // A quote left open would take the rows after it into one cell without a word.
        $line = CsvQuotes::open($content, $delimiter);
        if ($line !== null) {
            $refuse('quote', $line);
        }
        $stream = fopen('php://temp', 'r+') ?: $refuse('not_table');
        fwrite($stream, $content);
        rewind($stream);
        $rows = (function () use ($stream, $delimiter) {
            for ($number = 1; ($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false; $number++) {
                yield $number => $cells;
            }
        })();
        try {
            return self::list($rows, $maxRows, $refuse);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Every row of the first sheet of an XLSX file by its number, with the values as they are stored and not as
     * they look: "1234.5", never "1,234.50 EUR". What says no number for sure is a "#": a formula nobody has worked out
     * yet, or that failed, a number shown as a date ("2.5" typed in many countries is the second of May), and a text
     * like "1.234", which is a thousand in one country and little more than one in another.
     *
     * @return array<int, list<string>>
     *
     * @throws ValidationException
     */
    public static function cells(string $content): array
    {
        return self::sheet($content, fn (string $why, int $number = 0) => throw ValidationException::withMessages(['file' => __("core:table.{$why}", ['max' => $number, 'line' => $number])]), true);
    }

    /**
     * @param  iterable<int, array<array-key, string|null>>  $lines  by their number, the headings first
     * @param  Closure(string, int=): never  $refuse
     * @return array{columns: list<string>, rows: array<int, list<string>|null>}
     */
    private static function list(iterable $lines, int $maxRows, Closure $refuse): array
    {
        // An export marks a text that would run as a formula in a spreadsheet; the mark is no part of it.
        $clean = fn (?string $cell): string => Str::trim((string) preg_replace('/^\'(?=[=+\-@\t\r\n])/', '', (string) $cell));
        $columns = null;
        $rows = [];
        foreach ($lines as $number => $cells) {
            $cells = array_map($clean, array_values($cells));
            if ($columns === null) {
                // Spreadsheets like to add empty columns at the end.
                while ($cells !== [] && end($cells) === '') {
                    array_pop($cells);
                }
                $columns = $cells;
                if ($columns === [] || count($columns) > self::MAX_COLUMNS) {
                    $refuse($columns === [] ? 'empty' : 'too_many_columns', self::MAX_COLUMNS);
                }

                continue;
            }
            if (implode('', $cells) === '') {
                continue;
            }
            if (count($rows) === $maxRows) {
                $refuse('too_many', $maxRows);
            }
            $rows[$number] = implode('', array_slice($cells, count($columns))) !== '' ? null : array_slice($cells, 0, count($columns));
        }
        if ($columns === null || $rows === []) {
            $refuse('empty');
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * The cells of the first sheet as they look there, so a postal code keeps its zero. Of a formula the
     * value stored in the file counts: nothing is calculated and nothing is fetched.
     *
     * @param  Closure(string, int=): never  $refuse
     * @return array<int, list<string>>
     */
    private static function sheet(string $content, Closure $refuse, bool $stored = false): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'table');
        // Where PHP itself gives up, for time or memory, "finally" never comes.
        register_shutdown_function(static fn (): bool => is_file($path) && unlink($path));
        try {
            file_put_contents($path, $content);

            // One column more than a list may have shows that there are too many.
            return XlsxSheet::read($path, self::MAX_COLUMNS + 1, $stored, $refuse);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            // A damaged part ends in many ways, also in errors of PHP itself.
            $refuse('not_table');
        } finally {
            @unlink($path);
        }
    }
}
