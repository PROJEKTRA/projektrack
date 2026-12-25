<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Stringable;
use ZipArchive;

/**
 * Reads a list from a CSV file (S-1753) or the first sheet of an XLSX file (S-1795): the headings and the
 * cells as text. What a column holds and what a cell may say is the matter of whoever asked for the list.
 */
final class TableFile
{
    public const int MAX_KILOBYTES = 2048;

    public const int MAX_COLUMNS = 60;

    /** What a spreadsheet file may hold when it is unpacked, and how far down its first sheet is looked at. */
    private const int UNPACKED_BYTES = 20_000_000;

    private const int LAST_ROW = 5000;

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
    private static function sheet(string $content, Closure $refuse): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'table');
        $book = null;
        try {
            file_put_contents($path, $content);
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::RDONLY) !== true || $zip->locateName('xl/workbook.xml') === false) {
                $refuse('not_table');
            }
            // Looked at before anything is unpacked: a small file can hold gigabytes.
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $size += (int) (($zip->statIndex($i) ?: [])['size'] ?? 0);
            }
            if ($zip->numFiles > 1000 || $size > self::UNPACKED_BYTES) {
                $refuse('too_large');
            }
            $zip->close();

            $filter = new class(self::LAST_ROW, self::MAX_COLUMNS + 1) implements IReadFilter
            {
                public bool $cut = false;

                public function __construct(private readonly int $rows, private readonly int $columns) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    $this->cut = $this->cut || $row > $this->rows;

                    return $row <= $this->rows && Coordinate::columnIndexFromString($columnAddress) <= $this->columns;
                }
            };
            $reader = new Xlsx;
            $reader->setReadEmptyCells(false)->setReadFilter($filter);
            $reader->setLoadSheetsOnly([$reader->listWorksheetNames($path)[0] ?? $refuse('empty')]);
            $book = $reader->load($path);
            if ($filter->cut) {
                $refuse('too_many', self::LAST_ROW);
            }
            $lines = [];
            foreach ($book->getSheet(0)->getCellCollection()->getSortedCoordinates() as $coordinate) {
                $cell = $book->getSheet(0)->getCell($coordinate);
                [$column, $row] = [Coordinate::columnIndexFromString($cell->getColumn()), $cell->getRow()];
                $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                $lines[$row] ??= [];
                while (count($lines[$row]) < $column - 1) {
                    $lines[$row][] = '';
                }
                $lines[$row][] = is_scalar($value) || $value instanceof Stringable ? NumberFormat::toFormattedString(is_bool($value) || $value instanceof Stringable ? (string) $value : $value, (string) $cell->getStyle()->getNumberFormat()->getFormatCode()) : '';
            }
            ksort($lines);

            return $lines;
        } catch (ReaderException) {
            $refuse('not_table');
        } finally {
            $book?->disconnectWorksheets();
            @unlink($path);
        }
    }
}
