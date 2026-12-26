<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Closure;
use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * The cells of the first sheet of an XLSX file. Only the parts with its texts, formats of numbers and cells are opened,
 * each once and from the front to the end: a library that builds the whole workbook lets a small file take minutes in
 * many ways (security reviews of 0.28).
 */
final class XlsxSheet
{
    private const int PARTS = 1000;

    /** What the file may hold when it is unpacked, and what of it is read. */
    private const int UNPACKED_BYTES = 20_000_000;

    private const int XML_BYTES = 8_000_000;

    private const int LAST_ROW = 5000;

    /** Also empty ones; the longest list, 500 rows of 60 cells, needs 30,000. */
    private const int MAX_CELLS = 40_000;

    /** All cells together: one long text can stand in every cell. */
    private const int TEXT_BYTES = 8_000_000;

    /** The longest format and the longest text of a cell a spreadsheet program takes, in characters. */
    private const int MAX_FORMAT = 255;

    private const int MAX_TEXT = 32_767;

    /** The library compares every character of a format with the others, in each cell: the squares of all lengths together. 30,000 cells with 80 characters fit. */
    private const int MAX_FORMATTING = 200_000_000;

    /** Elements of the two editions of the standard. All others are for other programs and skipped with what stands in them. */
    private const array LANGUAGES = ['http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'http://purl.oclc.org/ooxml/spreadsheetml/main', 'http://schemas.openxmlformats.org/package/2006/relationships'];

    private int $xml = 0;

    /** @param Closure(string, int=): never $refuse */
    private function __construct(private readonly ZipArchive $zip, private readonly Closure $refuse) {}

    /**
     * @param  Closure(string, int=): never  $refuse
     * @param  bool  $stored  the values as they are stored, see TableFile::cells(), and not as they look
     * @return array<int, list<string>> by the number of the row
     *
     * @throws RuntimeException when the file is damaged
     */
    public static function read(string $path, int $columns, bool $stored, Closure $refuse): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $refuse('not_table');
        }
        $calendar = Date::getExcelCalendar();
        try {
            // Looked at before anything is unpacked: a small file can hold gigabytes.
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $size += $zip->statIndex($i)['size'] ?? 0;
            }
            if ($zip->numFiles > self::PARTS || $size > self::UNPACKED_BYTES) {
                $refuse('too_large');
            }

            return new self($zip, $refuse)->cells($columns, $stored);
        } finally {
            Date::setExcelCalendar($calendar);
            $zip->close();
        }
    }

    /** @return array<int, list<string>> */
    private function cells(int $columns, bool $stored): array
    {
        [$sheet, $texts, $styles] = $this->parts();
        $texts = $texts === null ? [] : $this->texts($texts);
        $formats = $styles === null ? [] : $this->formats($styles);
        $found = [];
        [$row, $column, $cells, $bytes, $formatting] = [0, 0, 0, 0, 0];
        $cell = null;
        $in = '';
        $sound = $rows = false;
        foreach ($this->nodes($sheet) as $xml) {
            $name = $xml->localName;
            if ($xml->nodeType === XMLReader::ELEMENT) {
                // A number or a text holds nothing else.
                if ($in !== '') {
                    throw new RuntimeException('There is an element inside a value.');
                }
                if ($xml->depth === 1) {
                    $rows = $name === 'sheetData';
                } elseif (! $rows || $xml->depth !== (['row' => 2, 'c' => 3, 'f' => 4, 'v' => 4][$name] ?? $xml->depth)) {
                    continue;
                }
                if ($name === 'row') {
                    [$row, $column] = [(int) ($xml->getAttribute('r') ?? $row + 1), 0];
                } elseif ($name === 'c') {
                    if (++$cells > self::MAX_CELLS) {
                        ($this->refuse)('too_large');
                    }
                    [$letters, $number] = Coordinate::coordinateFromString($xml->getAttribute('r') ?? Coordinate::stringFromColumnIndex($column + 1).$row);
                    $column = Coordinate::columnIndexFromString($letters);
                    if ((int) $number > self::LAST_ROW && ! $xml->isEmptyElement) {
                        ($this->refuse)('too_many', self::LAST_ROW);
                    }
                    $cell = $xml->isEmptyElement || $column > $columns ? null : ['row' => (int) $number, 'type' => (string) $xml->getAttribute('t'), 'style' => (int) $xml->getAttribute('s'), 'formula' => false, 'value' => null, 'text' => ''];
                } elseif ($cell !== null && $name === 'f') {
                    $cell['formula'] = $xml->getAttribute('t') === 'shared';
                    $in = $xml->isEmptyElement ? '' : 'f';
                } elseif ($cell !== null && $name === 'v') {
                    if ($cell['value'] !== null) {
                        throw new RuntimeException('A cell has two values.');
                    }
                    $cell['value'] = '';
                    $in = $xml->isEmptyElement ? '' : 'v';
                } elseif ($name === 'rPh') {
                    $sound = ! $xml->isEmptyElement;
                } elseif ($cell !== null && $name === 't' && ! $sound) {
                    $in = $xml->isEmptyElement ? '' : 't';
                }
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                if ($name === 'c' && $cell !== null) {
                    $format = $formats[$cell['style']] ?? $formats[0] ?? NumberFormat::FORMAT_GENERAL;
                    $formatting += self::plain($format) ? 0 : strlen($format) ** 2;
                    $value = self::value($cell, $texts);
                    if ($formatting > self::MAX_FORMATTING || (is_string($value) && strlen($value) > self::MAX_TEXT && mb_strlen($value) > self::MAX_TEXT)) {
                        ($this->refuse)('too_large');
                    }
                    $text = self::says($value, $cell['formula'] && $cell['type'] !== 's', $format, $stored);
                    if ($text !== null) {
                        if (isset($found[$cell['row']][$column])) {
                            throw new RuntimeException('A cell is there twice.');
                        }
                        $bytes += strlen($text);
                        if ($bytes > self::TEXT_BYTES) {
                            ($this->refuse)('too_large');
                        }
                        $found[$cell['row']][$column] = $text;
                    }
                    $cell = null;
                }
                $sound = $sound && $name !== 'rPh';
                $in = '';
            } elseif ($cell !== null && $in !== '') {
                match ($in) {
                    'f' => $cell['formula'] = $cell['formula'] || $xml->value !== '',
                    'v' => $cell['value'] .= $xml->value,
                    default => $cell['text'] .= $xml->value,
                };
            }
        }
        ksort($found);
        $lines = [];
        foreach ($found as $number => $of) {
            $lines[$number] = array_values(array_replace(array_fill(1, max(array_keys($of)), ''), $of));
        }

        return $lines;
    }

    /**
     * @param  array{row: int, type: string, style: int, formula: bool, value: string|null, text: string}  $cell
     * @param  list<string>  $texts
     */
    private static function value(array $cell, array $texts): string|int|float|bool|null
    {
        $value = $cell['value'];

        return match ($cell['type']) {
            's' => $value === null || $value === '' ? '' : (ctype_digit(trim($value)) ? $texts[(int) trim($value)] ?? null : null) ?? throw new RuntimeException('A cell points to no text.'),
            'inlineStr' => $cell['formula'] ? $value : StringHelper::controlCharacterOOXML2PHP($cell['text']),
            'b' => $value === null ? null : $value !== '0' && $value !== '',
            'str', 'e', 'd' => $value,
            default => is_numeric($value) ? $value + 0 : $value,
        };
    }

    private static function says(string|int|float|bool|null $value, bool $formula, string $format, bool $stored): ?string
    {
        if (! $formula && ($value === null || $value === '')) {
            return null;
        }
        if (! $stored) {
            // The library writes 7.01 as 7.0099999999999998.
            return $value === null || self::plain($format) ? (string) $value : NumberFormat::toFormattedString(is_bool($value) ? (string) $value : $value, $format);
        }

        return match (true) {
            is_int($value), is_float($value) => ! is_finite($value) || self::isDay($format) ? '#' : (string) json_encode($value),
            ! is_string($value), preg_match('/^\d{1,3}(\.\d{3})+\z/', trim($value)) === 1 => '#',
            default => $value,
        };
    }

    /** Whether a number is shown as it is: it looks so, or the library shows another one (with conditions, and with a word beside "General"). */
    private static function plain(string $format): bool
    {
        return $format === '@' || preg_match('/general|\[[<>=]/i', $format) === 1;
    }

    /** Whether a letter of a day or a time is left without what is only printed, room, colours and currencies. */
    private static function isDay(string $format): bool
    {
        return preg_match('/[dmyhs]/i', preg_replace('/"[^"]*+"|[\\\\_*].|\[(?!(h+|m+|s+)\])[^\]]*+\]/isu', '', $format) ?? $format) === 1;
    }

    /** @return Generator<int, XMLReader> the elements of the standard and the text in them */
    private function nodes(string $part): Generator
    {
        $foreign = null;
        foreach (PlainXml::nodes($this->part($part)) as $xml) {
            if ($foreign !== null) {
                // Up to its own end.
                $foreign = $xml->depth === $foreign && $xml->nodeType === XMLReader::END_ELEMENT ? null : $foreign;
            } elseif ($xml->nodeType === XMLReader::ELEMENT && ($xml->localName === 'extLst' || ! in_array($xml->namespaceURI, self::LANGUAGES, true))) {
                $foreign = $xml->isEmptyElement ? null : $xml->depth;
            } elseif (in_array($xml->nodeType, [XMLReader::ELEMENT, XMLReader::END_ELEMENT, XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                yield $xml;
            }
        }
    }

    /** @return array{string, string|null, string|null} the names of the parts with the cells of the first sheet, the texts and the formats */
    private function parts(): array
    {
        $sheets = [];
        Date::setExcelCalendar(Date::CALENDAR_WINDOWS_1900);
        foreach ($this->nodes('xl/workbook.xml') as $xml) {
            if ($xml->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($xml->localName === 'workbookPr' && in_array($xml->getAttribute('date1904'), ['1', 'true'], true)) {
                Date::setExcelCalendar(Date::CALENDAR_MAC_1904);
            }
            if ($xml->localName === 'sheet') {
                $sheets[] = $xml->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships') ?? $xml->getAttributeNs('id', 'http://purl.oclc.org/ooxml/officeDocument/relationships') ?? '';
            }
        }
        $targets = [];
        foreach ($this->nodes('xl/_rels/workbook.xml.rels') as $xml) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'Relationship') {
                $target = (string) $xml->getAttribute('Target');
                $target = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
                $type = basename((string) $xml->getAttribute('Type'));
                $targets[$type][$type === 'worksheet' ? (string) $xml->getAttribute('Id') : ''] = $target;
            }
        }
        $first = array_find($sheets, fn (string $id): bool => isset($targets['worksheet'][$id])) ?? ($this->refuse)('empty');

        return [$targets['worksheet'][$first] ?? '', $targets['sharedStrings'][''] ?? null, $targets['styles'][''] ?? null];
    }

    /** @return list<string> the texts cells point to */
    private function texts(string $part): array
    {
        $texts = [];
        $text = '';
        $in = $sound = false;
        foreach ($this->nodes($part) as $xml) {
            if ($in && $xml->nodeType === XMLReader::ELEMENT) {
                throw new RuntimeException('There is an element inside a text.');
            }
            $open = $xml->nodeType === XMLReader::ELEMENT && ! $xml->isEmptyElement;
            match (true) {
                $xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si' => $open ? $text = '' : $texts[] = '',
                $open && $xml->localName === 'rPh' => $sound = true,
                $open && $xml->localName === 't' => $in = ! $sound,
                $xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'si' => $texts[] = StringHelper::controlCharacterOOXML2PHP($text),
                $xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'rPh' => $sound = false,
                $xml->nodeType === XMLReader::END_ELEMENT => $in = false,
                $in => $text .= $xml->value,
                default => null,
            };
        }

        return $texts;
    }

    /** @return list<string> the format of the numbers of each style */
    private function formats(string $part): array
    {
        $own = $styles = [];
        $in = false;
        foreach ($this->nodes($part) as $xml) {
            if ($xml->localName === 'cellXfs') {
                $in = $xml->nodeType === XMLReader::ELEMENT && ! $xml->isEmptyElement;
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'numFmt') {
                $own[(string) $xml->getAttribute('numFmtId')] ??= (string) $xml->getAttribute('formatCode');
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $in && $xml->localName === 'xf') {
                $styles[] = (string) $xml->getAttribute('numFmtId');
            }
        }

        return array_map(function (string $id) use ($own): string {
            $format = $own[$id] ?? ((int) $id < 164 ? NumberFormat::builtInFormatCode((int) $id) : '');

            if (mb_strlen($format) > self::MAX_FORMAT) {
                throw new RuntimeException('A format is longer than any program writes.');
            }

            return $format === '' ? NumberFormat::FORMAT_GENERAL : $format;
        }, $styles);
    }

    private function part(string $name): string
    {
        $part = $this->zip->statName($name, ZipArchive::FL_NOCASE) ?: throw new RuntimeException("There is no {$name}.");
        $this->xml += $part['size'];
        if ($this->xml > self::XML_BYTES) {
            ($this->refuse)('too_large');
        }

        return (string) $this->zip->getFromIndex($part['index']);
    }
}
