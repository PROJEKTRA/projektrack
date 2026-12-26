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
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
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

        // The places of the columns: person and work package only where the report shows them (S-1840), rate and amount keep theirs.
        $columns = ReportLook::columns($content);
        $at = array_map(fn (int $i): int => $i + 1, array_flip(['date', ...array_values(array_intersect(['user', 'package'], $columns)), 'description', 'hours', 'rate', 'amount', 'role', 'category', 'project']));
        $letter = array_map(Coordinate::stringFromColumnIndex(...), $at);
        [$h, $f, $g] = [$letter['hours'], $letter['rate'], $letter['amount']];
        foreach (array_diff_key($at, ['role' => 0, 'category' => 0, 'project' => 0], $report->with_amounts ? [] : ['rate' => 0, 'amount' => 0]) as $head => $i) {
            $sheet->getCell([$i, 1])->setValueExplicit($text("service_reports:column.{$head}"), DataType::TYPE_STRING);
        }
        // Job role and service category of each row (S-0953) for their subtotals; reports sealed before have neither.
        $sums = is_array($content['totals'] ?? null) ? $content['totals'] : [];
        // With a look of its own only what was chosen, as in the other files (S-1840).
        $extra = array_filter(array_intersect_key($at, ['role' => 0, 'category' => 0, 'project' => 0]), fn (string $by): bool => is_array($sums[$by] ?? null) && in_array($by, ReportLook::sums($content), true), ARRAY_FILTER_USE_KEY);
        foreach ($extra as $by => $i) {
            $sheet->getCell([$i, 1])->setValueExplicit($text("service_reports:column.{$by}"), DataType::TYPE_STRING);
        }
        $sheet->getStyle('A1:J1')->getFont()->setBold(true);

        $row = 1;
        // The first and last row of each group, by the row of its heading.
        $under = [];
        $heading = null;
        foreach (ReportLook::rows($content) as $line) {
            $row++;
            if (isset($line['heading'])) {
                $heading = $row;
                $sheet->getCell([1, $row])->setValueExplicit(is_scalar($line['heading']) ? (string) $line['heading'] : '', DataType::TYPE_STRING);
                $sheet->getStyle("A{$row}:{$g}{$row}")->getFont()->setBold(true);

                continue;
            }
            if ($heading !== null) {
                $under[$heading] = $row;
            }
            foreach (array_intersect(['date', 'user', 'package', 'description'], array_keys($at)) as $key) {
                $value = $line[$key] ?? '';
                $sheet->getCell([$at[$key], $row])->setValueExplicit(is_scalar($value) ? (string) $value : '', DataType::TYPE_STRING);
            }
            foreach ($extra as $key => $i) {
                $value = $line[$key] ?? '';
                $sheet->getCell([$i, $row])->setValueExplicit(is_scalar($value) ? (string) $value : '', DataType::TYPE_STRING);
            }
            // A fraction of a day, shown as hours and minutes.
            $minutes = is_int($line['minutes'] ?? null) ? $line['minutes'] : 0;
            $sheet->getCell([$at['hours'], $row])->setValue("={$minutes}/1440");
            $minor = $line['amount_minor'] ?? null;
            $currency = $line['currency'] ?? null;
            if (is_int($minor) && is_string($currency) && is_string($line['rate'] ?? null)) {
                $sheet->getCell([$at['rate'], $row])->setValueExplicit($line['rate'], DataType::TYPE_NUMERIC);
                $sheet->getCell([$at['amount'], $row])->setValueExplicit(Amount::decimal($minor, $currency), DataType::TYPE_NUMERIC);
                $sheet->getCell([$at['amount'], $row])->getStyle()->getNumberFormat()->setFormatCode(self::format($currency));
            }
        }
        $total = $row + 1;
        $sheet->getCell([1, $total])->setValueExplicit($text('service_reports:document.total'), DataType::TYPE_STRING);
        // SUBTOTAL leaves other subtotals out, so nothing is counted twice.
        foreach ($under as $head => $last) {
            $sheet->getCell([$at['hours'], $head])->setValue('=SUBTOTAL(9,'.$h.($head + 1).":{$h}{$last})");
        }
        $sheet->getCell([$at['hours'], $total])->setValue($under === [] ? "=SUM({$h}2:{$h}{$row})" : "=SUBTOTAL(9,{$h}2:{$h}{$row})");
        $sheet->getStyle("A{$total}:{$g}{$total}")->getFont()->setBold(true);
        $hours = ["{$h}{$total}"];

        // Subtotals as in the PDF, as formulas over the rows.
        $next = $total + 2;
        foreach (['project', 'package', 'user', 'role', 'category'] as $by) {
            if (in_array($by, ['project', 'role', 'category'], true) ? ! isset($extra[$by]) : ! in_array($by, $columns, true)) {
                continue;
            }
            $column = $letter[$by];
            $sheet->getCell([1, $next])->setValueExplicit($text("service_reports:document.per_{$by}"), DataType::TYPE_STRING);
            $amounts = $by === 'project' && $report->with_amounts && is_array($content['project_amounts'] ?? null) ? $content['project_amounts'] : null;
            if ($amounts !== null) {
                $sheet->getCell([$at['amount'], $next])->setValueExplicit($text('service_reports:column.amount'), DataType::TYPE_STRING);
            }
            $sheet->getStyle("A{$next}:{$g}{$next}")->getFont()->setBold(true);
            foreach (array_keys(is_array($sums[$by] ?? null) ? $sums[$by] : []) as $name) {
                $next++;
                $sheet->getCell([1, $next])->setValueExplicit((string) $name, DataType::TYPE_STRING);
                $sheet->getCell([$at['hours'], $next])->setValue('=SUMPRODUCT('.self::same("{$column}\$2:{$column}\${$row}", "A{$next}").",{$h}\$2:{$h}\${$row})");
                $hours[] = "{$h}{$next}";
                // The sealed amounts of the project, one row for each currency (S-1827).
                $first = true;
                foreach (is_array($amounts[$name] ?? null) ? $amounts[$name] : [] as $code => $minor) {
                    if (is_string($code) && is_int($minor)) {
                        $next += $first ? 0 : 1;
                        $first = false;
                        $sheet->getCell([$at['amount'], $next])->setValueExplicit(Amount::decimal($minor, $code), DataType::TYPE_NUMERIC);
                        $sheet->getCell([$at['amount'], $next])->getStyle()->getNumberFormat()->setFormatCode(self::format($code));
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
                $c = $letter['package'] ?? 'A';
                $sheet->getCell([$at['hours'], $next])->setValue('=SUMPRODUCT('.self::same("{$c}\$2:{$c}\${$row}", "A{$next}").",--({$f}\$2:{$f}\${$row}={$f}{$next}),{$h}\$2:{$h}\${$row})");
                $sheet->getCell([$at['rate'], $next])->setValueExplicit($rate, DataType::TYPE_NUMERIC);
                // Whole minutes times the hourly rate, rounded once to the minor unit.
                $sheet->getCell([$at['amount'], $next])->setValue("=ROUND(ROUND({$h}{$next}*1440,0)*{$f}{$next}/60,{$digits})");
                $hours[] = "{$h}{$next}";
                $next++;
            }
            $sheet->getCell([$at['amount'], $total])->setValue($groups === [] ? '=0' : "=SUM({$g}{$first}:{$g}".max($first, $next - 1).')');
            $sheet->getStyle("{$g}2:{$g}{$next}")->getNumberFormat()->setFormatCode(self::format($currency));
        }
        // Several currencies: the sealed sum of each (S-1827).
        foreach (count($totals) > 1 ? $totals : [] as $code => $minor) {
            if (is_string($code) && is_int($minor)) {
                $sheet->getCell([1, $next])->setValueExplicit($text('service_reports:document.amount'), DataType::TYPE_STRING);
                $sheet->getCell([$at['amount'], $next])->setValueExplicit(Amount::decimal($minor, $code), DataType::TYPE_NUMERIC);
                $sheet->getCell([$at['amount'], $next])->getStyle()->getNumberFormat()->setFormatCode(self::format($code));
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
        $sheet->getStyle("{$h}2:{$h}{$row}")->getNumberFormat()->setFormatCode('[h]:mm');
        foreach (array_intersect_key(['date' => 12, 'user' => 24, 'package' => 30, 'description' => 50, 'hours' => 10, 'rate' => 12, 'amount' => 16, 'role' => 24, 'category' => 24, 'project' => 30], $letter) as $key => $width) {
            $sheet->getColumnDimension($letter[$key])->setWidth($width);
        }
        $sheet->freezePane('A2');

        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        $file = tempnam($folder, 'sheet');
        try {
            // The sums stand in the file for viewers that do not calculate. Calculating them here takes minutes for a report
            // over many projects: there a spreadsheet program does it when it opens the file.
            // shortcut: such a file shows no sums in a mere viewer; write the sealed totals as values if somebody needs them there.
            (new Xlsx($book))->setPreCalculateFormulas($row * count($hours) + $row * count($under) < 30_000)->save((string) $file);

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
