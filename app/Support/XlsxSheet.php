<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Closure;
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

    /** The longest format a spreadsheet program takes. */
    private const int MAX_FORMAT = 255;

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
        [$row, $column, $cells, $bytes] = [0, 0, 0, 0];
        $cell = null;
        $in = '';
        $sound = false;
        foreach (PlainXml::nodes($this->part($sheet)) as $xml) {
            $name = $xml->localName;
            if ($xml->nodeType === XMLReader::ELEMENT) {
                if ($name === 'row') {
                    [$row, $column] = [(int) ($xml->getAttribute('r') ?? $row + 1), 0];
                } elseif ($name === 'c') {
                    if (++$cells > self::MAX_CELLS) {
                        ($this->refuse)('too_large');
                    }
                    [$letters, $number] = Coordinate::coordinateFromString($xml->getAttribute('r') ?? Coordinate::stringFromColumnIndex($column + 1).$row);
                    $column = Coordinate::columnIndexFromString($letters);
                    if ((int) $number > self::LAST_ROW) {
                        ($this->refuse)('too_many', self::LAST_ROW);
                    }
                    $cell = $xml->isEmptyElement || $column > $columns ? null : ['row' => (int) $number, 'type' => (string) $xml->getAttribute('t'), 'style' => (int) $xml->getAttribute('s'), 'formula' => false, 'value' => null, 'text' => ''];
                } elseif ($cell !== null && $name === 'f') {
                    $cell['formula'] = $xml->getAttribute('t') === 'shared';
                    $in = $xml->isEmptyElement ? '' : 'f';
                } elseif ($cell !== null && $name === 'v') {
                    $cell['value'] ??= '';
                    $in = $xml->isEmptyElement ? '' : 'v';
                } elseif ($name === 'rPh') {
                    $sound = ! $xml->isEmptyElement;
                } elseif ($cell !== null && $name === 't' && ! $sound) {
                    $in = $xml->isEmptyElement ? '' : 't';
                }
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                if ($name === 'c' && $cell !== null) {
                    $text = self::says($cell, $texts, $formats[$cell['style']] ?? $formats[0] ?? NumberFormat::FORMAT_GENERAL, $stored);
                    if ($text !== null) {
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
            } elseif ($cell !== null && $in !== '' && $xml->hasValue) {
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
    private static function says(array $cell, array $texts, string $format, bool $stored): ?string
    {
        $value = $cell['value'];
        $formula = $cell['formula'] && $cell['type'] !== 's';
        $value = match ($cell['type']) {
            's' => $value === null || $value === '' ? '' : $texts[(int) $value] ?? '',
            'inlineStr' => $formula ? $value : StringHelper::controlCharacterOOXML2PHP($cell['text']),
            'b' => $value === null ? null : $value !== '0' && $value !== '',
            'str', 'e', 'd' => $value,
            default => is_numeric($value) ? $value + 0 : $value,
        };
        if (! $formula && ($value === null || $value === '')) {
            return null;
        }
        if (! $stored) {
            return $value === null ? '' : NumberFormat::toFormattedString(is_bool($value) ? (string) $value : $value, $format);
        }

        return match (true) {
            is_int($value), is_float($value) => ! is_finite($value) || Date::isDateTimeFormatCode($format) ? '#' : (string) json_encode($value),
            ! is_string($value), preg_match('/^\d{1,3}(\.\d{3})+\z/', trim($value)) === 1 => '#',
            default => $value,
        };
    }

    /** @return array{string, string|null, string|null} the names of the parts with the cells of the first sheet, the texts and the formats */
    private function parts(): array
    {
        $sheets = [];
        Date::setExcelCalendar(Date::CALENDAR_WINDOWS_1900);
        foreach (PlainXml::nodes($this->part('xl/workbook.xml')) as $xml) {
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
        foreach (PlainXml::nodes($this->part('xl/_rels/workbook.xml.rels')) as $xml) {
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
        foreach (PlainXml::nodes($this->part($part)) as $xml) {
            $open = $xml->nodeType === XMLReader::ELEMENT && ! $xml->isEmptyElement;
            match (true) {
                $xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si' => $open ? $text = '' : $texts[] = '',
                $open && $xml->localName === 'rPh' => $sound = true,
                $open && $xml->localName === 't' => $in = ! $sound,
                $xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'si' => $texts[] = StringHelper::controlCharacterOOXML2PHP($text),
                $xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'rPh' => $sound = false,
                $xml->nodeType === XMLReader::END_ELEMENT => $in = false,
                $in && $xml->hasValue => $text .= $xml->value,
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
        foreach (PlainXml::nodes($this->part($part)) as $xml) {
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

            return $format === '' || strlen($format) > self::MAX_FORMAT ? NumberFormat::FORMAT_GENERAL : $format;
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
