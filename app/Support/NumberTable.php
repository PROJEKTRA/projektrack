<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use App\Domain\Money\Amount;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * A table of figures as a workbook others can count on with (S-2049): amounts, hours and shares are numbers, every
 * text is text, so nothing a person typed runs as a formula. A cell with null is empty: not known, never 0.
 *
 * @phpstan-type NumberColumn array{name: string, kind: 'text'|'minutes'|'amount'|'percent', beside: string}
 * @phpstan-type NumberRow array{cells: list<string|int|null>, currency: string|null}
 */
final class NumberTable
{
    /**
     * @param  string  $title  a text of the program
     * @param  list<array{0: string, 1: string}>  $about  label and value, above the table
     * @param  list<NumberColumn>  $columns  beside: head of the second column of hours (h:mm) and of amounts (currency)
     * @param  list<NumberRow>  $rows  one currency for the amounts of a row
     * @param  list<NumberRow>  $totals
     * @param  list<string>  $notes  below the table
     */
    public static function xlsx(string $title, array $about, array $columns, array $rows, array $totals, array $notes, bool $rtl = false): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setRightToLeft($rtl);
        $row = 1;
        self::text($sheet, 1, $row, $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        foreach ($about as [$label, $value]) {
            $row++;
            self::text($sheet, 1, $row, $label);
            self::text($sheet, 2, $row, $value);
        }
        $row += 2;
        $at = 1;
        foreach ($columns as $column) {
            self::text($sheet, $at++, $row, $column['name']);
            if (in_array($column['kind'], ['minutes', 'amount'], true)) {
                self::text($sheet, $at++, $row, $column['beside']);
            }
        }
        $last = Coordinate::stringFromColumnIndex(max(1, $at - 1));
        $sheet->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
        $sheet->getDefaultColumnDimension()->setWidth(16);
        $sheet->getColumnDimension('A')->setWidth(36);
        $sheet->freezePane('A'.($row + 1));
        foreach ([...$rows, ...$totals] as $i => $line) {
            $row++;
            $at = 1;
            foreach ($columns as $c => $column) {
                $value = $line['cells'][$c] ?? null;
                $at += self::cell($sheet, $at, $row, $column['kind'], $value, $line['currency']);
            }
            if ($i >= count($rows)) {
                $sheet->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
            }
        }
        $row++;
        foreach ($notes as $note) {
            self::text($sheet, 1, ++$row, $note);
        }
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

    /** Hours and minutes, "-1:30". */
    public static function hours(int $minutes): string
    {
        return ($minutes < 0 ? '-' : '').intdiv(abs($minutes), 60).':'.sprintf('%02d', abs($minutes) % 60);
    }

    private static function cell(Worksheet $sheet, int $at, int $row, string $kind, string|int|null $value, ?string $currency): int
    {
        $width = in_array($kind, ['minutes', 'amount'], true) ? 2 : 1;
        if (! is_int($value)) {
            // An empty text would count as something in a cell.
            if (is_string($value) && $value !== '') {
                self::text($sheet, $at, $row, $value);
            }

            return $width;
        }
        [$number, $format] = match (true) {
            // Exact enough that the sum of the hours is the sum of the minutes; two decimals are shown.
            $kind === 'minutes' => [(string) BigDecimal::of($value)->dividedBy(60, 10, RoundingMode::HalfUp), '#,##0.00'],
            $kind === 'amount' && $currency !== null => [Amount::decimal($value, $currency), self::format($currency)],
            default => [(string) $value, '#,##0'],
        };
        $sheet->getCell([$at, $row])->setValueExplicit($number, DataType::TYPE_NUMERIC);
        $sheet->getStyle([$at, $row])->getNumberFormat()->setFormatCode($format);
        if ($kind === 'minutes') {
            self::text($sheet, $at + 1, $row, self::hours($value));
        } elseif ($kind === 'amount' && $currency !== null) {
            self::text($sheet, $at + 1, $row, $currency);
        }

        return $width;
    }

    private static function format(string $currency): string
    {
        $digits = Currency::of($currency)->getDefaultFractionDigits();

        return '#,##0'.($digits > 0 ? '.'.str_repeat('0', $digits) : '');
    }

    private static function text(Worksheet $sheet, int $at, int $row, string $value): void
    {
        $sheet->getCell([$at, $row])->setValueExplicit($value, DataType::TYPE_STRING);
    }
}
