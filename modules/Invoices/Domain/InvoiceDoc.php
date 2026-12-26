<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Countries;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\I18n\UsStates;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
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
        // Number, language and currency as sealed; the row may say otherwise after issue.
        $number = self::text($c, 'number');
        $locale = self::text($c, 'locale') !== '' ? self::text($c, 'locale') : $invoice->locale;
        $currency = self::text($c, 'currency') !== '' ? self::text($c, 'currency') : $invoice->currency;
        $labels = is_array($c['labels'] ?? null) ? $c['labels'] : [];
        $t = function (string $id, array $args = []) use ($labels, $locale): string {
            /** @var array<string, mixed> $args */
            $sealed = $labels[$id] ?? null;

            return self::clean(is_string($sealed) ? ($this->strings->format($id, $sealed, $args, $locale) ?? $sealed) : $this->strings->get($id, $args, $locale));
        };
        $format = is_string($c['format'] ?? null) ? new RegionalFormat($c['format'], $this->tenant->current()->timezone, Formats::datePattern($c['format'])) : $this->pdf->format($locale);
        $rtl = $this->strings->direction($locale) === 'rtl';
        // Amounts isolated in a right to left document (QA-45).
        $money = fn (mixed $minor): string => ($rtl ? "\u{2068}" : '').$format->money(is_int($minor) ? $minor : 0, $currency).($rtl ? "\u{2069}" : '');
        $percent = fn (mixed $ppm): string => Pdf::decimal(Amount::percent(is_int($ppm) ? $ppm : 0), 0, $format->locale).' %';
        $seller = self::map($c['seller'] ?? null);
        $buyer = self::map($c['buyer'] ?? null);
        $address = self::map($buyer['address'] ?? null);
        $tax = self::map($buyer['tax'] ?? null);
        $kind = self::text($c, 'kind');

        $word = new PhpWord;
        // A copy, never mistaken for the original (BL-031): the PDF and the e-invoice are the documents of record.
        $word->getDocInfo()->setCreator('')->setLastModifiedBy('')->setTitle($t('invoices:document.copy_title', ['number' => $number]));
        // The font and size of the design, with the closest Word font (BL-067).
        $design = InvoiceDesign::clean(self::map($c['design'] ?? null));
        $word->setDefaultFontName(in_array($design['font'] ?? '', ['serif', 'freeserif'], true) ? 'Times New Roman' : 'Arial');
        $word->setDefaultFontSize(['small' => 8, 'large' => 10][$design['size'] ?? ''] ?? 9);
        $section = $word->addSection(['bidi' => $rtl]);
        $line = fn (string $text, array $font = []) => $section->addText($text, ['rtl' => $rtl, ...$font], ['bidi' => $rtl, 'spaceAfter' => 0]);
        // Numbers, codes, names and amounts isolated in a right to left document, so Latin text keeps its order (QA-37, QA-45).
        $iso = fn (string $text): string => $rtl && $text !== '' ? "\u{2068}{$text}\u{2069}" : $text;

        foreach (InvoiceDesign::lines($design['header_line'] ?? '') as $text) {
            $line($iso(self::clean($text)), ['size' => 7.5]);
        }
        $line(implode(', ', array_map($iso, array_filter([self::text($seller, 'name'), self::text($seller, 'street'), UsStates::place(self::text($seller, 'postal_code'), self::text($seller, 'city'), self::text($seller, 'region'), self::text($seller, 'country')), $this->country(self::text($seller, 'country'), $locale)]))), ['size' => 7.5]);
        $section->addTextBreak();
        foreach ([self::text($buyer, 'name'), self::text($address, 'line1'), self::text($address, 'line2'), UsStates::place(self::text($address, 'postal_code'), self::text($address, 'city'), self::text($address, 'region'), self::text($address, 'country_code'))] as $text) {
            if ($text !== '') {
                $line($iso($text));
            }
        }
        if (self::text($address, 'country_code') !== self::text($seller, 'country')) {
            $line($this->country(self::text($address, 'country_code'), $locale));
        }
        foreach (['tax_number', 'vat_id'] as $key) {
            if (self::text($tax, $key) !== '') {
                $line($t("invoices:document.{$key}").': '.$iso(self::text($tax, $key)));
            }
        }
        $section->addTextBreak();
        // The cancellation of a credit note is named as such, not as the cancellation of an invoice (BL-036).
        $takeBack = $kind === 'cancellation' && self::text($c, 'cancels_kind') === 'credit_note';
        $section->addText(($takeBack ? $t('invoices:document.credit_note_cancellation') : $t($kind === 'invoice' && ($c['advance'] ?? false) === true ? 'invoices:document.down_payment' : "invoices:document.{$kind}")).' '.$iso($number), ['size' => 16, 'bold' => true, 'rtl' => $rtl], ['bidi' => $rtl]);
        $line($t('invoices:document.copy_notice', ['number' => $number, 'hash' => (string) $invoice->content_hash]), ['bold' => true]);
        $line($t('invoices:document.issue_date').': '.$format->day(self::text($c, 'issue_date')));
        foreach (['place_of_issue' => 'place_of_issue', 'fiscal_reference' => 'fiscal_number'] as $key => $label) {
            if (self::text($c, $key) !== '') {
                $line($t("invoices:document.{$label}").': '.$iso(self::text($c, $key)));
            }
        }
        if (($c['advance'] ?? false) !== true) {
            $line($t('invoices:document.service_period').': '.$format->day(self::text($c, 'service_from')).' - '.$format->day(self::text($c, 'service_to')));
        }
        $line($t('invoices:document.customer_number').': '.$iso(self::text($buyer, 'number')));
        if (self::text($c, 'cancels') !== '') {
            $reference = $takeBack
                ? $t('invoices:document.cancels_credit_note', ['number' => $iso(self::text($c, 'cancels')), 'invoice' => $iso(self::text($c, 'invoice'))])
                : $t($kind === 'credit_note' ? 'invoices:document.credits' : 'invoices:document.cancels', ['number' => $iso(self::text($c, 'cancels'))]);
            $line($reference.' ('.$format->day(self::text($c, 'cancels_date')).')');
        }
        if (self::text($c, 'po_number') !== '') {
            $line($t('invoices:document.po_number').': '.$iso(self::text($c, 'po_number')));
        }
        if (self::text($c, 'contract_number') !== '') {
            $line($t('invoices:document.contract_number').': '.$iso(self::text($c, 'contract_number')));
        }
        $shipTo = self::map($c['ship_to'] ?? null);
        if ($shipTo !== []) {
            $line($t('invoices:document.ship_to').': '.$iso(implode(', ', array_filter([self::text($shipTo, 'line1'), self::text($shipTo, 'line2'), UsStates::place(self::text($shipTo, 'postal_code'), self::text($shipTo, 'city'), self::text($shipTo, 'region'), self::text($shipTo, 'country_code'))]))));
        }
        $project = self::map($c['project'] ?? null);
        if (self::text($project, 'number') !== '') {
            $line($t('invoices:document.project').': '.$iso(self::text($project, 'number')).' '.$iso(self::text($project, 'name')));
        }
        $report = self::map($c['service_report'] ?? null);
        if (self::text($report, 'label') !== '') {
            $line($t('invoices:document.service_report', ['number' => $iso(self::text($report, 'label'))]));
        }
        if (self::text($c, 'replaces') !== '' && $kind === 'invoice') {
            $line($t('invoices:document.replaces', ['number' => $iso(self::text($c, 'replaces'))]).' ('.$format->day(self::text($c, 'replaces_date')).')');
        }
        $exchange = self::map($c['exchange'] ?? null);
        if (self::text($exchange, 'rate') !== '') {
            $line($t('invoices:document.exchange_rate', ['from' => $iso(self::text($exchange, 'from')), 'rate' => $iso(Pdf::decimal(self::text($exchange, 'rate'), 0, $format->locale)), 'to' => $iso(self::text($exchange, 'to')), 'date' => $format->day(self::text($exchange, 'date'))]));
        }
        foreach (self::rows($c['fields'] ?? null) as $field) {
            if (($field['print'] ?? false) === true) {
                $line(self::text($field, 'label').': '.$iso(self::text($field, 'text')));
            }
        }
        $section->addTextBreak();
        foreach (array_filter(explode("\n", $design['intro'] ?? '')) as $text) {
            $line(self::clean(trim($text)));
        }

        $table = $this->table($section, $rtl);
        $columns = InvoiceDesign::columns($design['columns'] ?? null);
        // Numbers stand at the end, the columns of text at the start.
        $ends = array_keys(array_intersect($columns, ['quantity', 'unit_price', 'tax_rate', 'net']));
        $this->row($table, array_map(fn (string $column): string => $t("invoices:document.{$column}"), $columns), true, $rtl, ends: $ends);
        foreach (self::rows($c['lines'] ?? null) as $row) {
            $minutes = $row['minutes'] ?? null;
            $quantity = is_int($minutes) ? self::hours($minutes) : Pdf::decimal(self::text($row, 'quantity'), 0, $format->locale);
            $cells = [
                'position' => (string) (is_int($row['position'] ?? null) ? $row['position'] : ''), 'description' => $iso(self::text($row, 'description')).(is_int($row['discount_ppm'] ?? null) ? ' ('.$t('invoices:document.line_discount', ['percent' => Pdf::decimal(Amount::percent($row['discount_ppm']), 0, $format->locale)]).')' : ''), 'quantity' => $iso($quantity).' '.$t('invoices:unit.'.self::text($row, 'unit')),
                'unit_price' => $iso(Pdf::decimal(self::text($row, 'unit_price'), 2, $format->locale)), 'tax_rate' => $percent($row['rate_ppm'] ?? 0), 'net' => $money($row['net_minor'] ?? 0),
            ];
            $this->row($table, array_map(fn (string $column): string => $cells[$column], $columns), false, $rtl, ends: $ends);
        }
        $section->addTextBreak();
        $totals = $this->table($section, $rtl);
        if (is_int($c['discount_minor'] ?? null)) {
            $this->row($totals, [$t('invoices:document.subtotal'), $money($c['subtotal_minor'] ?? 0)], false, $rtl);
            $this->row($totals, [$t('invoices:document.discount', ['percent' => Pdf::decimal(Amount::percent(is_int($c['discount_ppm'] ?? null) ? $c['discount_ppm'] : 0), 0, $format->locale)]), $money(-$c['discount_minor'])], false, $rtl);
        }
        $advances = self::rows($c['advances'] ?? null);
        $whole = $advances === [] ? $c : self::map($c['before_advances'] ?? null);
        $this->row($totals, [$t('invoices:document.net_total'), $money($whole['net_minor'] ?? 0)], false, $rtl);
        foreach (self::rows($whole['groups'] ?? null) as $group) {
            $this->row($totals, [$t('invoices:document.tax_on', ['rate' => Pdf::decimal(Amount::percent(is_int($group['rate_ppm'] ?? null) ? $group['rate_ppm'] : 0), 0, $format->locale), 'net' => $money($group['net_minor'] ?? 0)]), $money($group['tax_minor'] ?? 0)], false, $rtl);
            $parts = self::rows($group['parts'] ?? null);
            foreach (count($parts) > 1 ? $parts : [] as $part) {
                $this->row($totals, [$iso(self::text($part, 'name')).' '.$percent($part['rate_ppm'] ?? 0), $money($part['tax_minor'] ?? 0)], false, $rtl);
            }
        }
        $total = match ($kind) {
            'credit_note' => 'invoices:document.credited_total',
            'cancellation' => $takeBack ? 'invoices:document.credit_note_cancelled_total' : 'invoices:document.cancelled_total',
            default => $advances === [] ? 'invoices:document.gross_total' : 'invoices:document.to_pay',
        };
        if ($advances !== []) {
            $this->row($totals, [$t('invoices:document.whole_total'), $money($whole['gross_minor'] ?? 0)], true, $rtl);
        }
        foreach ($advances as $advance) {
            $this->row($totals, [$t('invoices:document.advance_less', ['number' => $iso(self::text($advance, 'number')), 'date' => $format->day(self::text($advance, 'date'))]), $money(is_int($advance['gross_minor'] ?? null) ? -$advance['gross_minor'] : 0)], false, $rtl);
            $this->row($totals, [$t('invoices:document.advance_tax', ['net' => $money($advance['net_minor'] ?? 0), 'tax' => $money($advance['tax_minor'] ?? 0)]), ''], false, $rtl);
        }
        $this->row($totals, [$t($total), $money($c['gross_minor'] ?? 0)], true, $rtl);
        $section->addTextBreak();
        $counter = self::map($c['counter'] ?? null);
        if (is_int($counter['gross_minor'] ?? null)) {
            $line($t('invoices:document.counter_value', ['amount' => $iso($format->money($counter['gross_minor'], self::text($counter, 'currency'))), 'rate' => $iso(Pdf::decimal(self::text($counter, 'rate'), 0, $format->locale)), 'date' => $format->day(self::text($counter, 'date'))]));
        }
        foreach (array_filter(is_array($c['notices'] ?? null) ? $c['notices'] : [], is_string(...)) as $notice) {
            $section->addText(self::clean($notice), ['rtl' => $rtl], ['bidi' => $rtl]);
        }
        if (self::text($c, 'reason') !== '') {
            $section->addText(self::text($c, 'reason'), ['rtl' => $rtl], ['bidi' => $rtl]);
        }
        if ($kind === 'invoice' && ($advances === [] || $c['gross_minor'] > 0)) {
            $payment = self::map($c['payment'] ?? null);
            $terms = is_int($payment['days'] ?? null) ? ' '.$t('invoices:document.terms', ['days' => $payment['days']]) : '';
            foreach (array_filter([$t('invoices:document.pay_until', ['date' => $format->day(self::text($c, 'due_date'))]).$terms, self::text($payment, 'remittance'), self::text($payment, 'late_fee'), self::text($c, 'bank_charges') === '' ? '' : $t('invoices:document.bank_charges.'.self::text($c, 'bank_charges'))]) as $text) {
                $section->addText($text, ['rtl' => $rtl], ['bidi' => $rtl]);
            }
        }
        foreach (array_filter(explode("\n", $design['outro'] ?? '')) as $text) {
            $section->addText(self::clean(trim($text)), ['rtl' => $rtl], ['bidi' => $rtl]);
        }
        $ids = array_filter([
            self::text($seller, 'tax_number') === '' ? '' : $t('invoices:document.tax_number').': '.$iso(self::text($seller, 'tax_number')),
            self::text($seller, 'vat_id') === '' ? '' : $t('invoices:document.vat_id').': '.$iso(self::text($seller, 'vat_id')),
            ...array_map($iso, Seller::registry($seller, $t)),
        ]);
        // The company data at the foot of every page, never part of the text that flows (S-1744).
        $footer = $section->addFooter();
        $company = implode(', ', array_map($iso, array_filter([self::text($seller, 'name'), self::text($seller, 'street'), UsStates::place(self::text($seller, 'postal_code'), self::text($seller, 'city'), self::text($seller, 'region'), self::text($seller, 'country')), self::text($seller, 'contact')])));
        foreach ([$company, implode(' ', $ids), trim($iso(self::text($seller, 'bank')).' '.$iso(self::text($seller, 'iban')).' '.$iso(self::text($seller, 'bic')))] as $text) {
            if ($text !== '') {
                $footer->addText($text, ['rtl' => $rtl, 'size' => 7.5], ['bidi' => $rtl, 'spaceAfter' => 0]);
            }
        }
        foreach (InvoiceDesign::lines($design['footer_line'] ?? '') as $text) {
            $footer->addText($iso(self::clean($text)), ['rtl' => $rtl, 'size' => 7.5], ['bidi' => $rtl, 'spaceAfter' => 0]);
        }
        $footer->addPreserveText('{PAGE} / {NUMPAGES}', ['size' => 7], ['alignment' => Jc::CENTER]);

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
        return Countries::name($code, $locale);
    }

    private function table(Section $section, bool $rtl): Table
    {
        return $section->addTable(['borderSize' => 4, 'borderColor' => 'CCCCCC', 'cellMargin' => 60, 'bidiVisual' => $rtl, 'width' => 5000, 'unit' => 'pct']);
    }

    /**
     * @param  list<string>  $cells
     * @param  int  $numbers  from this column on numbers stand at the end
     * @param  list<int>|null  $ends  the columns that stand at the end, when not simply the last ones
     */
    private function row(Table $table, array $cells, bool $bold, bool $rtl, int $numbers = 1, ?array $ends = null): void
    {
        $table->addRow(null, ['cantSplit' => true]);
        foreach ($cells as $i => $text) {
            $table->addCell()->addText($text, ['bold' => $bold, 'rtl' => $rtl], ['bidi' => $rtl, 'spaceAfter' => 0, 'alignment' => ($ends === null ? $i >= $numbers : in_array($i, $ends, true)) ? Jc::END : Jc::START]);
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
        return is_scalar($data[$key] ?? null) ? self::clean((string) $data[$key]) : '';
    }

    /** Characters XML does not know are dropped, as in the e-invoice; everything else is escaped by the writer. */
    private static function clean(string $text): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text);
    }

    private static function hours(int $minutes): string
    {
        return ($minutes < 0 ? '-' : '').intdiv(abs($minutes), 60).':'.sprintf('%02d', abs($minutes) % 60);
    }
}
