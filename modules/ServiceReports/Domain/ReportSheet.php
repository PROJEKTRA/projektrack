<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Domain\Money\Amount;
use App\I18n\Strings;
use Brick\Money\Currency;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * A service report as a workbook. Totals are formulas; every text is written
 * as text, so nothing a person typed runs as a formula.
 */
final class ReportSheet
{
    public function __construct(private readonly Strings $strings) {}

    public function render(ServiceReport $report): string
    {
        $content = $report->content();
        $labels = is_array($content['labels'] ?? null) ? $content['labels'] : [];
        $text = fn (string $id): string => is_string($labels[$id] ?? null) ? $labels[$id] : $this->strings->get($id, [], $report->locale);
        $counted = fn (string $id, int $count): string => is_string($labels[$id] ?? null) ? ($this->strings->format($id, $labels[$id], ['count' => $count], $report->locale) ?? '') : $this->strings->get($id, ['count' => $count], $report->locale);
        // What the report does not show (S-1827): time without a rate, and projects its author may not use.
        $missing = array_filter(['unvalued' => $report->with_amounts ? $content['unvalued'] ?? 0 : 0, (is_array($content['scope'] ?? null) && ($content['scope']['kind'] ?? null) === 'person' ? 'left_out_person' : 'left_out') => $content['left_out'] ?? 0], fn (mixed $n): bool => is_int($n) && $n > 0);
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('')->setLastModifiedBy('')->setTitle($report->number);
        // Hours are fractions of a day. In the 1900 calendar a spreadsheet shows the
        // negative hours of a correction as ########; the 1904 calendar shows them with
        // a minus sign. Dates are written as text, so the calendar changes nothing else.
        $book->setExcelCalendar(Date::CALENDAR_MAC_1904);
        $sheet = $book->getActiveSheet();
        $sheet->setTitle($report->number);
        $sheet->setRightToLeft($this->strings->direction($report->locale) === 'rtl');

        $heads = ['date', 'user', 'package', 'description', 'hours', ...($report->with_amounts ? ['rate', 'amount'] : [])];
        foreach ($heads as $i => $head) {
            $sheet->getCell([$i + 1, 1])->setValueExplicit($text("service_reports:column.{$head}"), DataType::TYPE_STRING);
        }
        // Job role and service category of each row (S-0953) for their subtotals; reports sealed before have neither.
        $sums = is_array($content['totals'] ?? null) ? $content['totals'] : [];
        $extra = array_filter(['role' => 8, 'category' => 9, 'project' => 10], fn (string $by): bool => is_array($sums[$by] ?? null), ARRAY_FILTER_USE_KEY);
        foreach ($extra as $by => $i) {
            $sheet->getCell([$i, 1])->setValueExplicit($text("service_reports:column.{$by}"), DataType::TYPE_STRING);
        }
        $sheet->getStyle('A1:J1')->getFont()->setBold(true);

        $row = 1;
        foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $line) {
            if (! is_array($line)) {
                continue;
            }
            $row++;
            foreach (['date', 'user', 'package', 'description'] as $i => $key) {
                $value = $line[$key] ?? '';
                $sheet->getCell([$i + 1, $row])->setValueExplicit(is_scalar($value) ? (string) $value : '', DataType::TYPE_STRING);
            }
            foreach ($extra as $key => $i) {
                $value = $line[$key] ?? '';
                $sheet->getCell([$i, $row])->setValueExplicit(is_scalar($value) ? (string) $value : '', DataType::TYPE_STRING);
            }
            // A fraction of a day, shown as hours and minutes.
            $minutes = is_int($line['minutes'] ?? null) ? $line['minutes'] : 0;
            $sheet->getCell([5, $row])->setValue("={$minutes}/1440");
            $minor = $line['amount_minor'] ?? null;
            $currency = $line['currency'] ?? null;
            if (is_int($minor) && is_string($currency) && is_string($line['rate'] ?? null)) {
                $sheet->getCell([6, $row])->setValueExplicit($line['rate'], DataType::TYPE_NUMERIC);
                $sheet->getCell([7, $row])->setValueExplicit(Amount::decimal($minor, $currency), DataType::TYPE_NUMERIC);
                $sheet->getCell([7, $row])->getStyle()->getNumberFormat()->setFormatCode(self::format($currency));
            }
        }
        $total = $row + 1;
        $sheet->getCell([1, $total])->setValueExplicit($text('service_reports:document.total'), DataType::TYPE_STRING);
        $sheet->getCell([5, $total])->setValue("=SUM(E2:E{$row})");
        $sheet->getStyle("A{$total}:G{$total}")->getFont()->setBold(true);
        $hours = ["E{$total}"];

        // Subtotals as in the PDF, as formulas over the rows.
        $next = $total + 2;
        foreach (['project' => 'J', 'package' => 'C', 'user' => 'B', 'role' => 'H', 'category' => 'I'] as $by => $column) {
            if (in_array($by, ['project', 'role', 'category'], true) && ! isset($extra[$by])) {
                continue;
            }
            $sheet->getCell([1, $next])->setValueExplicit($text("service_reports:document.per_{$by}"), DataType::TYPE_STRING);
            $amounts = $by === 'project' && $report->with_amounts && is_array($content['project_amounts'] ?? null) ? $content['project_amounts'] : null;
            if ($amounts !== null) {
                $sheet->getCell([7, $next])->setValueExplicit($text('service_reports:column.amount'), DataType::TYPE_STRING);
            }
            $sheet->getStyle("A{$next}:G{$next}")->getFont()->setBold(true);
            foreach (array_keys(is_array($sums[$by] ?? null) ? $sums[$by] : []) as $name) {
                $next++;
                $sheet->getCell([1, $next])->setValueExplicit((string) $name, DataType::TYPE_STRING);
                $sheet->getCell([5, $next])->setValue('=SUMPRODUCT('.self::same("{$column}\$2:{$column}\${$row}", "A{$next}").",E\$2:E\${$row})");
                $hours[] = "E{$next}";
                // The sealed amounts of the project, one row for each currency (S-1827).
                $first = true;
                foreach (is_array($amounts[$name] ?? null) ? $amounts[$name] : [] as $code => $minor) {
                    if (is_string($code) && is_int($minor)) {
                        $next += $first ? 0 : 1;
                        $first = false;
                        $sheet->getCell([7, $next])->setValueExplicit(Amount::decimal($minor, $code), DataType::TYPE_NUMERIC);
                        $sheet->getCell([7, $next])->getStyle()->getNumberFormat()->setFormatCode(self::format($code));
                    }
                }
            }
            $next += 2;
        }

        // The amount as in the sealed report and the invoice: rounded once per package
        // and rate, so it can differ from the sum of the rows. Several currencies are
        // never added up.
        $totals = is_array($content['amounts'] ?? null) ? $content['amounts'] : [];
        $currency = array_key_first($totals);
        if (count($totals) === 1 && is_string($currency) && is_int($totals[$currency])) {
            $digits = Currency::of($currency)->getDefaultFractionDigits();
            $groups = [];
            foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $line) {
                if (is_array($line) && is_int($line['amount_minor'] ?? null) && is_string($line['rate'] ?? null) && is_scalar($line['package'] ?? null)) {
                    $groups["{$line['package']}|{$line['rate']}"] = [(string) $line['package'], $line['rate']];
                }
            }
            $first = $next;
            foreach ($groups as [$package, $rate]) {
                $sheet->getCell([1, $next])->setValueExplicit($package, DataType::TYPE_STRING);
                $sheet->getCell([5, $next])->setValue('=SUMPRODUCT('.self::same("C\$2:C\${$row}", "A{$next}").",--(F\$2:F\${$row}=F{$next}),E\$2:E\${$row})");
                $sheet->getCell([6, $next])->setValueExplicit($rate, DataType::TYPE_NUMERIC);
                // Whole minutes times the hourly rate, rounded once to the minor unit.
                $sheet->getCell([7, $next])->setValue("=ROUND(ROUND(E{$next}*1440,0)*F{$next}/60,{$digits})");
                $hours[] = "E{$next}";
                $next++;
            }
            $sheet->getCell([7, $total])->setValue($groups === [] ? '=0' : '=SUM(G'.$first.':G'.max($first, $next - 1).')');
            $sheet->getStyle("G2:G{$next}")->getNumberFormat()->setFormatCode(self::format($currency));
        }
        // Several currencies: the sealed sum of each (S-1827).
        foreach (count($totals) > 1 ? $totals : [] as $code => $minor) {
            if (is_string($code) && is_int($minor)) {
                $sheet->getCell([1, $next])->setValueExplicit($text('service_reports:document.amount'), DataType::TYPE_STRING);
                $sheet->getCell([7, $next])->setValueExplicit(Amount::decimal($minor, $code), DataType::TYPE_NUMERIC);
                $sheet->getCell([7, $next])->getStyle()->getNumberFormat()->setFormatCode(self::format($code));
                $next++;
            }
        }
        foreach ($missing as $what => $count) {
            $next++;
            $sheet->getCell([1, $next])->setValueExplicit($counted("service_reports:document.{$what}", $count), DataType::TYPE_STRING);
        }
        if (is_array($content['scope'] ?? null) && ($content['scope']['kind'] ?? null) === 'person') {
            $sheet->getCell([1, $next + 1])->setValueExplicit($text('service_reports:document.internal'), DataType::TYPE_STRING);
        }
        foreach ($hours as $cell) {
            $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('[h]:mm');
        }
        $sheet->getStyle("E2:E{$row}")->getNumberFormat()->setFormatCode('[h]:mm');
        foreach (['A' => 12, 'B' => 24, 'C' => 30, 'D' => 50, 'E' => 10, 'F' => 12, 'G' => 16, 'H' => 24, 'I' => 24, 'J' => 30] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A2');

        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        $file = tempnam($folder, 'sheet');
        try {
            // The sums stand in the file for viewers that do not calculate. Calculating them here takes minutes for a report
            // over many projects: there a spreadsheet program does it when it opens the file.
            // shortcut: such a file shows no sums in a mere viewer; write the sealed totals as values if somebody needs them there.
            (new Xlsx($book))->setPreCalculateFormulas($row * count($hours) < 30_000)->save((string) $file);

            return (string) file_get_contents((string) $file);
        } finally {
            @unlink((string) $file);
            $book->disconnectWorksheets();
        }
    }

    /**
     * 1 for each row whose text equals the cell, 0 otherwise. EXACT tells case
     * apart and knows no wildcards and no length limit, unlike a SUMIF criterion.
     */
    private static function same(string $range, string $cell): string
    {
        return "--EXACT({$range},{$cell})";
    }

    private static function format(string $currency): string
    {
        $digits = Currency::of($currency)->getDefaultFractionDigits();

        return '#,##0'.($digits > 0 ? '.'.str_repeat('0', $digits) : '').' "'.$currency.'"';
    }
}
