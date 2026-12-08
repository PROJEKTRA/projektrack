<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
use Locale;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Writer\Word2007;

/**
 * An issued document as a Word file (BL-031), from its sealed content and in
 * its sealed words. The PDF and the e-invoice stay the documents of record.
 */
final class InvoiceDoc
{
    public function __construct(
        private readonly Strings $strings,
        private readonly Pdf $pdf,
        private readonly TenantContext $tenant,
    ) {}

    public function render(Invoice $invoice): string
    {
        Settings::setOutputEscapingEnabled(true);
        $c = $invoice->content();
        $labels = is_array($c['labels'] ?? null) ? $c['labels'] : [];
        $t = function (string $id, array $args = []) use ($labels, $invoice): string {
            /** @var array<string, mixed> $args */
            $sealed = $labels[$id] ?? null;

            return is_string($sealed) ? ($this->strings->format($id, $sealed, $args, $invoice->locale) ?? $sealed) : $this->strings->get($id, $args, $invoice->locale);
        };
        $format = is_string($c['format'] ?? null) ? new RegionalFormat($c['format'], $this->tenant->current()->timezone, Formats::datePattern($c['format'])) : $this->pdf->format($invoice->locale);
        $rtl = $this->strings->direction($invoice->locale) === 'rtl';
        $currency = $invoice->currency;
        $money = fn (mixed $minor): string => $format->money(is_int($minor) ? $minor : 0, $currency);
        $percent = fn (mixed $ppm): string => Pdf::decimal(Amount::decimal(intdiv(is_int($ppm) ? $ppm : 0, 100), 'EUR'), 0, $format->locale).' %';
        $seller = self::map($c['seller'] ?? null);
        $buyer = self::map($c['buyer'] ?? null);
        $address = self::map($buyer['address'] ?? null);
        $tax = self::map($buyer['tax'] ?? null);
        $kind = self::text($c, 'kind');

        $word = new PhpWord;
        $word->getDocInfo()->setCreator('')->setLastModifiedBy('')->setTitle((string) $invoice->number);
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize(9);
        $section = $word->addSection(['bidi' => $rtl]);
        $line = fn (string $text, array $font = []) => $section->addText($text, ['rtl' => $rtl, ...$font], ['bidi' => $rtl, 'spaceAfter' => 0]);

        $line(implode(', ', array_filter([self::text($seller, 'name'), self::text($seller, 'street'), trim(self::text($seller, 'postal_code').' '.self::text($seller, 'city')), $this->country(self::text($seller, 'country'), $invoice->locale)])), ['size' => 7.5]);
        $section->addTextBreak();
        foreach ([self::text($buyer, 'name'), self::text($address, 'line1'), self::text($address, 'line2'), trim(self::text($address, 'postal_code').' '.self::text($address, 'city'))] as $text) {
            if ($text !== '') {
                $line($text);
            }
        }
        if (self::text($address, 'country_code') !== self::text($seller, 'country')) {
            $line($this->country(self::text($address, 'country_code'), $invoice->locale));
        }
        foreach (['tax_number', 'vat_id'] as $key) {
            if (self::text($tax, $key) !== '') {
                $line($t("invoices:document.{$key}").': '.self::text($tax, $key));
            }
        }
        $section->addTextBreak();
        $section->addText($t("invoices:document.{$kind}").' '.$invoice->number, ['size' => 16, 'bold' => true, 'rtl' => $rtl], ['bidi' => $rtl]);
        $line($t('invoices:document.issue_date').': '.$format->day(self::text($c, 'issue_date')));
        $line($t('invoices:document.service_period').': '.$format->day(self::text($c, 'service_from')).' - '.$format->day(self::text($c, 'service_to')));
        $line($t('invoices:document.customer_number').': '.self::text($buyer, 'number'));
        if (self::text($c, 'cancels') !== '') {
            $line($t($kind === 'credit_note' ? 'invoices:document.credits' : 'invoices:document.cancels', ['number' => self::text($c, 'cancels')]).' ('.$format->day(self::text($c, 'cancels_date')).')');
        }
        $report = self::map($c['service_report'] ?? null);
        if (self::text($report, 'label') !== '') {
            $line($t('invoices:document.service_report', ['number' => self::text($report, 'label')]));
        }
        $section->addTextBreak();

        $table = $this->table($section, $rtl);
        $this->row($table, [$t('invoices:document.position'), $t('invoices:document.description'), $t('invoices:document.quantity'), $t('invoices:document.unit_price'), $t('invoices:document.tax_rate'), $t('invoices:document.net')], true, $rtl, 2);
        foreach (self::rows($c['lines'] ?? null) as $row) {
            $minutes = $row['minutes'] ?? null;
            $quantity = is_int($minutes) ? self::hours($minutes) : Pdf::decimal(self::text($row, 'quantity'), 0, $format->locale);
            $this->row($table, [
                (string) (is_int($row['position'] ?? null) ? $row['position'] : ''), self::text($row, 'description'), $quantity.' '.$t('invoices:unit.'.self::text($row, 'unit')),
                Pdf::decimal(self::text($row, 'unit_price'), 2, $format->locale), $percent($row['rate_ppm'] ?? 0), $money($row['net_minor'] ?? 0),
            ], false, $rtl, 2);
        }
        $section->addTextBreak();
        $totals = $this->table($section, $rtl);
        $this->row($totals, [$t('invoices:document.net_total'), $money($c['net_minor'] ?? 0)], false, $rtl);
        foreach (self::rows($c['groups'] ?? null) as $group) {
            $this->row($totals, [$t('invoices:document.tax_on', ['rate' => Pdf::decimal(Amount::decimal(intdiv(is_int($group['rate_ppm'] ?? null) ? $group['rate_ppm'] : 0, 100), 'EUR'), 0, $format->locale), 'net' => $money($group['net_minor'] ?? 0)]), $money($group['tax_minor'] ?? 0)], false, $rtl);
        }
        $total = match ($kind) {
            'credit_note' => 'invoices:document.credited_total',
            'cancellation' => 'invoices:document.cancelled_total',
            default => 'invoices:document.gross_total',
        };
        $this->row($totals, [$t($total), $money($c['gross_minor'] ?? 0)], true, $rtl);
        $section->addTextBreak();
        foreach (array_filter(is_array($c['notices'] ?? null) ? $c['notices'] : [], is_string(...)) as $notice) {
            $section->addText($notice, ['rtl' => $rtl], ['bidi' => $rtl]);
        }
        if (self::text($c, 'reason') !== '') {
            $section->addText(self::text($c, 'reason'), ['rtl' => $rtl], ['bidi' => $rtl]);
        }
        if ($kind === 'invoice') {
            $section->addText($t('invoices:document.pay_until', ['date' => $format->day(self::text($c, 'due_date'))]), ['rtl' => $rtl], ['bidi' => $rtl]);
        }
        $ids = array_filter([
            self::text($seller, 'tax_number') === '' ? '' : $t('invoices:document.tax_number').': '.self::text($seller, 'tax_number'),
            self::text($seller, 'vat_id') === '' ? '' : $t('invoices:document.vat_id').': '.self::text($seller, 'vat_id'),
        ]);
        foreach ([implode(' ', $ids), trim(self::text($seller, 'bank').' '.self::text($seller, 'iban').' '.self::text($seller, 'bic')), self::text($seller, 'contact')] as $text) {
            if ($text !== '') {
                $line($text, ['size' => 7.5]);
            }
        }

        $folder = storage_path('framework/sheets');
        File::ensureDirectoryExists($folder, 0700);
        Settings::setTempDir($folder);
        $file = (string) tempnam($folder, 'doc');
        try {
            (new Word2007($word))->save($file);

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    private function country(string $code, string $locale): string
    {
        return $code === '' ? '' : (Locale::getDisplayRegion('und-'.$code, $locale) ?: $code);
    }

    private function table(Section $section, bool $rtl): Table
    {
        return $section->addTable(['borderSize' => 4, 'borderColor' => 'CCCCCC', 'cellMargin' => 60, 'bidiVisual' => $rtl, 'width' => 5000, 'unit' => 'pct']);
    }

    /**
     * @param  list<string>  $cells
     * @param  int  $numbers  from this column on numbers stand at the end
     */
    private function row(Table $table, array $cells, bool $bold, bool $rtl, int $numbers = 1): void
    {
        $table->addRow(null, ['cantSplit' => true]);
        foreach ($cells as $i => $text) {
            $table->addCell()->addText($text, ['bold' => $bold, 'rtl' => $rtl], ['bidi' => $rtl, 'spaceAfter' => 0, 'alignment' => $i >= $numbers ? Jc::END : Jc::START]);
        }
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter(self::map($value), is_array(...)));
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string
    {
        return is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
    }

    private static function hours(int $minutes): string
    {
        return ($minutes < 0 ? '-' : '').intdiv(abs($minutes), 60).':'.sprintf('%02d', abs($minutes) % 60);
    }
}
