<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LibXMLError;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Stringable;
use Throwable;
use XMLReader;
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
     * The parts a list is read from. All others are taken out first: the library looks for a part wherever another one
     * says it is, so what is not counted must not be there.
     */
    private const string PARTS = '~^(\[Content_Types\]\.xml|_rels/\.rels|xl/[^/]+\.xml|xl/_rels/workbook\.xml\.rels|xl/(worksheets|theme)/[^/]+\.xml)\z~i';

    /** What is read: its elements take many times this in memory. */
    private const int XML_BYTES = 8_000_000;

    /** Cells looked at, also empty ones: each takes time and memory. The longest list, 500 rows of 60 cells, needs 30,000. */
    private const int MAX_CELLS = 40_000;

    /** What the cells may take while they are read; the longest list takes 50 million. One long text can stand in every cell. */
    private const int MEMORY_BYTES = 64_000_000;

    /**
     * What an element costs says nothing about its length: a format written with five characters takes 5 KB of memory,
     * and each format is looked up among those of numbers. All parts of a file together may hold this many.
     */
    private const array MAX_ELEMENTS = [
        'xf' => 5000, 'numFmt' => 500, 'font' => 5000, 'fill' => 5000, 'border' => 5000, 'dxf' => 2000, 'cfRule' => 2000, 'dataValidation' => 2000, 'comment' => 2000, 'mergeCell' => 5000, 'row' => 40_000,
        // The reader goes through every column one of them spans, for every row; those of a sheet are taken out before.
        'col' => 20,
        // All sheets with the name of the first are read, also the same one again and again.
        'sheet' => 200,
        // Bounded where they are read, by the number of cells.
        'c' => 200_000, 'v' => 200_000, 'f' => 200_000, 'is' => 200_000, 'si' => 200_000, 't' => 200_000,
    ];

    private const int OTHER_ELEMENTS = 20_000;

    /** Of one element. Each is compared with all others, so many take minutes. */
    private const int MAX_ATTRIBUTES = 100;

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
        $book = null;
        try {
            file_put_contents($path, $content);
            $zip = new ZipArchive;
            if ($zip->open($path) !== true || $zip->locateName('xl/workbook.xml') === false) {
                $refuse('not_table');
            }
            // Looked at before anything is unpacked: a small file can hold gigabytes.
            [$size, $xml, $parts] = [0, 0, []];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                ['name' => $name, 'size' => $bytes] = $zip->statIndex($i) ?: ['name' => '', 'size' => 0];
                $size += $bytes;
                if (preg_match(self::PARTS, $name) === 1) {
                    $parts[$i] = $name;
                    $xml += $bytes;
                }
            }
            if ($zip->numFiles > 1000 || $size > self::UNPACKED_BYTES || $xml > self::XML_BYTES) {
                $refuse('too_large');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (! isset($parts[$i])) {
                    $zip->deleteIndex($i);
                }
            }
            // The width of columns says nothing here.
            foreach (array_filter($parts, fn (string $name): bool => stripos($name, 'xl/worksheets/') === 0) as $i => $name) {
                $sheet = (string) $zip->getFromIndex($i);
                // One is normal; each that is never closed is looked for to the end of the sheet.
                if (preg_match_all('~<(?:[^\s<>/:]+:)?cols\b~', $sheet) > 20) {
                    $refuse('too_large');
                }
                $zip->addFromString($name, preg_replace('~<((?:[^\s<>/:]+:)?)cols\b[^>]*>.*?</\1cols\s*>~s', '', $sheet) ?? $refuse('not_table'));
            }
            $zip->close();
            // Counted in the file the library gets, not in the one that came.
            $zip->open($path);
            self::weigh($zip, $refuse);
            $zip->close();

            $filter = new class(self::LAST_ROW, self::MAX_COLUMNS + 1, self::MAX_CELLS, memory_get_usage() + self::MEMORY_BYTES, $refuse) implements IReadFilter
            {
                public function __construct(private readonly int $rows, private readonly int $columns, private int $left, private readonly int $memory, private readonly Closure $refuse) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    // Stopped here and not after reading: by then the time and the memory are gone.
                    if ($row > $this->rows) {
                        ($this->refuse)('too_many', $this->rows);
                    }
                    if (--$this->left < 0 || memory_get_usage() > $this->memory) {
                        ($this->refuse)('too_large');
                    }

                    return Coordinate::columnIndexFromString($columnAddress) <= $this->columns;
                }
            };
            $reader = new Xlsx;
            $reader->setReadEmptyCells(false)->setReadFilter($filter);
            $reader->setLoadSheetsOnly([$reader->listWorksheetNames($path)[0] ?? $refuse('empty')]);
            $book = $reader->load($path);
            $lines = [];
            foreach ($book->getSheet(0)->getCellCollection()->getSortedCoordinates() as $coordinate) {
                $cell = $book->getSheet(0)->getCell($coordinate);
                [$column, $row] = [Coordinate::columnIndexFromString($cell->getColumn()), $cell->getRow()];
                $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                $lines[$row] ??= [];
                while (count($lines[$row]) < $column - 1) {
                    $lines[$row][] = '';
                }
                if ($stored) {
                    $lines[$row][] = match (true) {
                        is_int($value), is_float($value) => Date::isDateTimeFormatCode((string) $cell->getStyle()->getNumberFormat()->getFormatCode()) ? '#' : (string) json_encode($value),
                        $cell->isFormula() && ! is_string($value) => '#',
                        is_bool($value), (is_string($value) || $value instanceof Stringable) && preg_match('/^\d{1,3}(\.\d{3})+\z/', trim((string) $value)) === 1 => '#',
                        is_scalar($value) || $value instanceof Stringable => (string) $value,
                        default => '',
                    };

                    continue;
                }
                $lines[$row][] = is_scalar($value) || $value instanceof Stringable ? NumberFormat::toFormattedString(is_bool($value) || $value instanceof Stringable ? (string) $value : $value, (string) $cell->getStyle()->getNumberFormat()->getFormatCode()) : '';
            }
            ksort($lines);

            return $lines;
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            // A damaged part ends in many ways, also in errors of PHP itself.
            $refuse('not_table');
        } finally {
            $book?->disconnectWorksheets();
            @unlink($path);
        }
    }

    /**
     * Refuses a file whose elements are more than a list needs, whatever their prefix. Only plain parts are counted
     * at all: what the library could read in another way than it is read here is refused, not understood.
     *
     * @param  Closure(string, int=): never  $refuse
     */
    private static function weigh(ZipArchive $zip, Closure $refuse): void
    {
        $seen = [];
        $errors = libxml_use_internal_errors(true);
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $part = (string) $zip->getFromIndex($i);
                if ($part === '') {
                    continue;
                }
                // One mark of the byte order at most, no other encoding, and no definitions of what stands nowhere in the text.
                if (preg_match('/\A(\xEF\xBB\xBF)?\s*</', $part) !== 1 || str_contains($part, "\0") || stripos($part, '<!DOCTYPE') !== false || (preg_match('/encoding\s*=\s*(["\'])(.+?)\1/s', $part, $encoding) === 1 && strcasecmp($encoding[2], 'UTF-8') !== 0)) {
                    $refuse('not_table');
                }
                for ($at = 0; $at !== false; $at = $next) {
                    $next = strpos($part, '<', $at + 1);
                    $length = ($next === false ? strlen($part) : $next) - $at;
                    if ($length > self::MAX_ATTRIBUTES * 4 && preg_match_all('/=\s*["\']/', substr($part, $at, $length)) > self::MAX_ATTRIBUTES) {
                        $refuse('too_large');
                    }
                }
                libxml_clear_errors();
                $xml = XMLReader::fromString($part, flags: LIBXML_NONET);
                while (@$xml->read()) {
                    if ($xml->nodeType === XMLReader::ELEMENT) {
                        $seen[$xml->localName] = ($seen[$xml->localName] ?? 0) + 1;
                        if ($seen[$xml->localName] > (self::MAX_ELEMENTS[$xml->localName] ?? self::OTHER_ELEMENTS)) {
                            $refuse('too_large');
                        }
                    }
                }
                // Behind the place where reading stopped nothing was counted.
                if (array_any(libxml_get_errors(), fn (LibXMLError $e): bool => $e->level === LIBXML_ERR_FATAL)) {
                    $refuse('not_table');
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }
}
