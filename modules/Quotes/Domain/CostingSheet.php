<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\I18n\Strings;
use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The costing of a version as a workbook (S-0996): cost, sales and margin are
 * formulas over the typed figures, so a changed price moves every total. Texts
 * are written as text, so nothing a person typed runs as a formula. CostingReader takes changed figures back.
 */
final class CostingSheet
{
    /** The hidden column N, counted from 0: what the sheet is of, and for each row its line and what was written there (S-1849). */
    public const int MARK = 13;

    /** Marks of rows that are no line: the discount on the total, and what the program adds up. */
    public const string TOTAL = 'total';

    public const string OWN = '-';

    /** Column => label. */
    private const array COLUMNS = ['A' => 'position', 'B' => 'description', 'C' => 'choice', 'D' => 'counts', 'E' => 'quantity', 'F' => 'unit', 'G' => 'unit_cost', 'H' => 'unit_price', 'I' => 'discount', 'J' => 'cost', 'K' => 'sales', 'L' => 'margin', 'M' => 'margin_percent'];

    public function __construct(private readonly Strings $strings) {}

    public function render(Quote $quote, QuoteVersion $version, string $locale): string
    {
        $t = fn (string $id): string => $this->strings->get($id, [], $locale);
        $digits = Currency::of($quote->currency)->getDefaultFractionDigits();
        $money = '#,##0'.($digits > 0 ? '.'.str_repeat('0', $digits) : '').' "'.$quote->currency.'"';
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('')->setLastModifiedBy('')->setTitle($quote->number);
        $sheet = $book->getActiveSheet();
        // A sheet name has at most 31 characters and no slash, colon, brackets, asterisk or question mark.
        $sheet->setTitle(substr(str_replace(['/', '\\', '?', '*', ':', '[', ']'], '-', $quote->number), 0, 31));
        $sheet->setRightToLeft($this->strings->direction($locale) === 'rtl');
        foreach (self::COLUMNS as $column => $label) {
            $sheet->getCell("{$column}1")->setValueExplicit($t("quotes:costing.{$label}"), DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth($column === 'B' ? 50 : 14);
        }
        $mark = fn (int $row, string $value) => $sheet->getCell("N{$row}")->setValueExplicit($value, DataType::TYPE_STRING);
        $mark(1, "projektrack:{$quote->id}:{$version->version}");
        $sheet->getColumnDimension('N')->setVisible(false);
        $row = 1;
        $lines = $version->lines()->get();
        $counting = Quotes::counting($lines)->pluck('position')->all();
        foreach ($lines as $line) {
            $row++;
            foreach (['A' => (string) $line->position, 'D' => in_array($line->position, $counting, true) ? '1' : '0', 'E' => $line->quantity, ...($line->unit_cost === null ? [] : ['G' => $line->unit_cost]), 'H' => $line->unit_price, 'I' => (string) BigDecimal::ofUnscaledValue($line->discount_ppm, 6)] as $column => $value) {
                $sheet->getCell("{$column}{$row}")->setValueExplicit($value, DataType::TYPE_NUMERIC);
            }
            foreach (['B' => $line->description, 'C' => $t("quotes:choice.{$line->choice}"), 'F' => $t("invoices:unit.{$line->unit}")] as $column => $value) {
                $sheet->getCell("{$column}{$row}")->setValueExplicit($value, DataType::TYPE_STRING);
            }
            $mark($row, implode('|', [$line->key(), $line->quantity, $line->unit_cost ?? '', $line->unit_price, $line->discount_ppm]));
            // An unknown cost stays empty until somebody writes it; the margin waits for it.
            $sheet->getCell("J{$row}")->setValue("=IF(G{$row}=\"\",0,ROUND(E{$row}*G{$row},{$digits}))");
            $sheet->getCell("K{$row}")->setValue("=ROUND(E{$row}*H{$row}*(1-I{$row}),{$digits})");
            $sheet->getCell("L{$row}")->setValue("=IF(G{$row}=\"\",\"\",K{$row}-J{$row})");
            $sheet->getCell("M{$row}")->setValue("=IF(G{$row}=\"\",\"\",IF(K{$row}=0,0,L{$row}/K{$row}))");
        }
        // Totals over the lines that count (column D), as the quote adds them up.
        $last = max(2, $row);
        $sum = $row + 2;
        $sheet->getCell("B{$sum}")->setValueExplicit($t('quotes:costing.subtotal'), DataType::TYPE_STRING);
        $sheet->getCell("K{$sum}")->setValue("=SUMPRODUCT(D2:D{$last},K2:K{$last})");
        $discount = $sum + 1;
        $sheet->getCell("B{$discount}")->setValueExplicit($t('quotes:costing.total_discount'), DataType::TYPE_STRING);
        $sheet->getCell("I{$discount}")->setValueExplicit((string) BigDecimal::ofUnscaledValue($version->discount_ppm, 6), DataType::TYPE_NUMERIC);
        $sheet->getCell("K{$discount}")->setValue("=-ROUND(K{$sum}*I{$discount},{$digits})");
        $total = $sum + 2;
        $sheet->getCell("B{$total}")->setValueExplicit($t('quotes:costing.total'), DataType::TYPE_STRING);
        $sheet->getCell("J{$total}")->setValue("=SUMPRODUCT(D2:D{$last},J2:J{$last})");
        $sheet->getCell("K{$total}")->setValue("=K{$sum}+K{$discount}");
        $sheet->getCell("L{$total}")->setValue("=K{$total}-J{$total}");
        $sheet->getCell("M{$total}")->setValue("=IF(K{$total}=0,0,L{$total}/K{$total})");

        if (Quotes::counting($lines)->contains(fn (QuoteLine $l): bool => $l->cost_minor === null)) {
            $sheet->getCell('B'.($total + 1))->setValueExplicit($t('quotes:cost_missing'), DataType::TYPE_STRING);
        }
        foreach ([$sum, $total, $total + 1] as $own) {
            $mark($own, self::OWN);
        }
        $mark($discount, self::TOTAL."|{$version->discount_ppm}");

        $sheet->getStyle('A1:M1')->getFont()->setBold(true);
        $sheet->getStyle("A{$total}:M{$total}")->getFont()->setBold(true);
        $sheet->getStyle("G2:H{$total}")->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle("J2:L{$total}")->getNumberFormat()->setFormatCode($money);
        foreach (["I2:I{$total}", "M2:M{$total}"] as $range) {
            $sheet->getStyle($range)->getNumberFormat()->setFormatCode('0.00%');
        }
        $sheet->freezePane('A2');

        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        $file = (string) tempnam($folder, 'sheet');
        try {
            (new Xlsx($book))->save($file);

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
            $book->disconnectWorksheets();
        }
    }
}
