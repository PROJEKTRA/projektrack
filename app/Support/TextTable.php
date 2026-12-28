<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * A list as a file for a spreadsheet. Every cell is text, so nothing a person
 * typed runs as a formula.
 */
final class TextTable
{
    public const array FORMATS = ['csv', 'xlsx'];

    /**
     * @param  list<string>  $head
     * @param  list<list<string>>  $rows
     */
    public static function response(string $name, string $format, array $head, array $rows, bool $rtl = false): Response
    {
        return new Response($format === 'xlsx' ? self::xlsx($head, $rows, $rtl) : self::csv($head, $rows), 200, [
            'Content-Type' => $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'.'.($format === 'xlsx' ? 'xlsx' : 'csv').'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param  list<string>  $head
     * @param  list<list<string>>  $rows
     */
    public static function csv(array $head, array $rows): string
    {
        $cell = fn (string $text): string => '"'.str_replace('"', '""', preg_match('/^-?\d+(\.\d+)?$/D', $text) !== 1 && preg_match('/^[=+\-@\t\r\n]/', $text) === 1 ? "'{$text}" : $text).'"';

        return "\xEF\xBB\xBF".implode('', array_map(fn (array $row): string => implode(';', array_map($cell, $row))."\r\n", [$head, ...$rows]));
    }

    /**
     * @param  list<string>  $head
     * @param  list<list<string>>  $rows
     */
    public static function xlsx(array $head, array $rows, bool $rtl = false): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setRightToLeft($rtl);
        foreach ([$head, ...$rows] as $r => $row) {
            foreach ($row as $c => $value) {
                $sheet->getCell([$c + 1, $r + 1])->setValueExplicit($value, DataType::TYPE_STRING);
            }
        }
        $sheet->freezePane('A2');
        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        $file = (string) tempnam($folder, 'table');
        try {
            (new Xlsx($book))->save($file);

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
            $book->disconnectWorksheets();
        }
    }
}
