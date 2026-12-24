<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Support\CsvQuotes;
use App\Support\TextTable;
use Illuminate\Validation\ValidationException;

/**
 * The catalogue as a CSV file (S-1739): the columns are the fields of an item, in any order. Prices stay
 * decimal text. What a person typed never runs as a formula in a spreadsheet (TextTable), and the mark that
 * keeps it so is taken off again when the file is read back.
 */
final class CatalogCsv
{
    public const array COLUMNS = ['name', 'description', 'unit', 'unit_price', 'currency', 'locale', 'rate_class'];

    public const int MAX_ROWS = 1000;

    public const int MAX_KILOBYTES = 2048;

    public static function write(): string
    {
        $rows = [];
        foreach (CatalogItem::query()->orderBy('name')->orderBy('id')->get() as $item) {
            $row = $item->row();
            $rows[] = array_map(fn (string $column): string => $row[$column], self::COLUMNS);
        }

        return TextTable::csv(self::COLUMNS, $rows);
    }

    /**
     * The rows of a file, by their number as a spreadsheet shows it (the heading is row 1). A row with more
     * cells than the heading is null. A file that cannot be read as a whole is refused.
     *
     * @return array<int, array<string, string>|null>
     *
     * @throws ValidationException
     */
    public static function read(string $content): array
    {
        $refuse = fn (string $why, ?string $columns = null, int $number = 0) => throw ValidationException::withMessages(['file' => __("invoices:catalog.import.error.{$why}", ['columns' => $columns, 'max' => $number, 'line' => $number])]);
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
        if (substr_count($content, $delimiter) > 20 * self::MAX_ROWS) {
            $refuse('not_csv');
        }
        $line = CsvQuotes::open($content, $delimiter);
        if ($line !== null) {
            $refuse('quote', number: $line);
        }
        $stream = fopen('php://temp', 'r+') ?: $refuse('not_csv');
        fwrite($stream, $content);
        rewind($stream);
        $head = array_map(fn (?string $cell): string => strtolower(trim((string) $cell)), fgetcsv($stream, 0, $delimiter, '"', '') ?: []);
        // Spreadsheets like to add empty columns at the end.
        while ($head !== [] && end($head) === '') {
            array_pop($head);
        }
        $sorted = $head;
        $expected = self::COLUMNS;
        sort($sorted);
        sort($expected);
        if ($sorted !== $expected) {
            fclose($stream);
            $refuse('columns', implode(', ', self::COLUMNS));
        }
        $rows = [];
        for ($number = 2; ($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false; $number++) {
            $cells = array_map(fn (?string $cell): string => trim((string) preg_replace('/^\'(?=[=+\-@\t\r\n])/', '', (string) $cell)), $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            if (count($rows) === self::MAX_ROWS) {
                fclose($stream);
                $refuse('too_many', number: self::MAX_ROWS);
            }
            $rows[$number] = implode('', array_slice($cells, count($head))) !== '' ? null
                : array_combine($head, array_slice(array_pad($cells, count($head), ''), 0, count($head)));
        }
        fclose($stream);
        if ($rows === []) {
            $refuse('empty');
        }

        return $rows;
    }
}
