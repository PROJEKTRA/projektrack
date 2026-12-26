<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Countries;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Writer\Word2007;

/**
 * A sent quote as a Word file, from its sealed content (S-0997).
 */
final class QuoteDoc
{
    public function __construct(private readonly Strings $strings, private readonly TenantContext $tenant) {}

    public function render(QuoteVersion $version): string
    {
        Settings::setOutputEscapingEnabled(true);
        $q = $version->content();
        $locale = self::text($q, 'locale');
        $currency = self::text($q, 'currency');
        $labels = self::map($q['labels'] ?? null);
        $t = function (string $id, array $args = []) use ($labels, $locale): string {
            /** @var array<string, mixed> $args */
            $sealed = $labels[$id] ?? null;

            return self::clean(is_string($sealed) ? ($this->strings->format($id, $sealed, $args, $locale) ?? $sealed) : $this->strings->get($id, $args, $locale));
        };
        $format = new RegionalFormat(self::text($q, 'format'), $this->tenant->current()->timezone, Formats::datePattern(self::text($q, 'format')));
        $rtl = $this->strings->direction($locale) === 'rtl';
        $iso = fn (string $text): string => $rtl && $text !== '' ? "\u{2068}{$text}\u{2069}" : $text;
        $money = fn (mixed $minor): string => $iso($format->money(is_int($minor) ? $minor : 0, $currency));
        $percent = fn (mixed $ppm): string => Pdf::decimal(Amount::percent(is_int($ppm) ? $ppm : 0), 0, $format->locale).' %';
        $number = self::text($q, 'number').' v'.$version->version;

        $word = new PhpWord;
        $word->getDocInfo()->setCreator('')->setLastModifiedBy('')->setTitle($number);
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize(9);
        $section = $word->addSection(['bidi' => $rtl]);
        $line = fn (string $text, array $font = []) => $section->addText($text, ['rtl' => $rtl, ...$font], ['bidi' => $rtl, 'spaceAfter' => 0]);
        $block = function (string $text) use ($line): void {
            foreach (preg_split('/\R/u', $text) ?: [] as $row) {
                $line($row);
            }
        };
        $party = function (array $p, array $address, string $country) use ($locale, $iso): array {
            /** @var array<array-key, mixed> $p */
            /** @var array<array-key, mixed> $address */
            return array_values(array_filter(array_map($iso, [self::text($p, 'name'), self::text($address, 'line1').self::text($address, 'street'), self::text($address, 'line2'), trim(self::text($address, 'postal_code').' '.self::text($address, 'city')), $country === '' ? '' : Countries::name($country, $locale)])));
        };
        $seller = self::map($q['seller'] ?? null);
        $buyer = self::map($q['buyer'] ?? null);
        $address = self::map($buyer['address'] ?? null);

        $line(implode(', ', $party($seller, $seller, self::text($seller, 'country'))), ['size' => 7.5]);
        $section->addTextBreak();
        array_map($line, $party($buyer, $address, self::text($address, 'country_code')));
        $section->addTextBreak();
        $line($t('quotes:document.quote').' '.$iso($number), ['size' => 16, 'bold' => true]);
        $line($iso(self::text($q, 'title')), ['bold' => true]);
        $line($t('quotes:document.date').': '.$format->day(self::text($q, 'date')));
        $line($t('quotes:document.valid_until').': '.$format->day(self::text($q, 'valid_until')));
        $line($t('quotes:document.customer_number').': '.$iso(self::text($buyer, 'number')));
        $section->addTextBreak();
        if (self::text($q, 'intro') !== '') {
            $block(self::text($q, 'intro'));
            $section->addTextBreak();
        }
        $rows = array_filter(self::map($q['lines'] ?? null), is_array(...));
        $table = fn (): Table => $section->addTable(['borderSize' => 4, 'borderColor' => 'CCCCCC', 'cellMargin' => 60, 'bidiVisual' => $rtl, 'width' => 5000, 'unit' => 'pct']);
        foreach (['included', 'optional', 'alternative'] as $choice) {
            $own = array_filter($rows, fn (array $l): bool => ($l['choice'] ?? null) === $choice);
            if ($own === []) {
                continue;
            }
            if ($choice !== 'included') {
                $line($t("quotes:document.{$choice}"), ['bold' => true]);
                $line($t('quotes:document.not_in_total'));
            }
            $lines = $table();
            $this->row($lines, [$t('quotes:document.position'), $t('quotes:document.description'), $t('quotes:document.quantity'), $t('quotes:document.unit_price'), $t('quotes:document.amount')], true, $rtl, 2);
            foreach ($own as $l) {
                $discount = is_int($l['discount_ppm'] ?? null) && $l['discount_ppm'] > 0 ? ' ('.$t('quotes:document.discount', ['percent' => $percent($l['discount_ppm'])]).')' : '';
                $instead = is_int($l['replaces'] ?? null) ? ' ('.$t('quotes:document.replaces', ['position' => (string) $l['replaces']]).')' : '';
                $this->row($lines, [(string) self::text($l, 'position'), $iso(self::text($l, 'description')).$discount.$instead, $iso(Pdf::decimal(self::text($l, 'quantity'), 0, $format->locale)).' '.$t('invoices:unit.'.self::text($l, 'unit')), $iso(Pdf::decimal(self::text($l, 'unit_price'), 2, $format->locale)), $money($l['net_minor'] ?? 0)], false, $rtl, 2);
            }
            $section->addTextBreak();
        }
        $totals = $table();
        if (($q['discount_minor'] ?? 0) !== 0) {
            $this->row($totals, [$t('quotes:document.subtotal'), $money($q['subtotal_minor'] ?? 0)], false, $rtl);
            $this->row($totals, [$t('quotes:document.discount', ['percent' => $percent($q['discount_ppm'] ?? 0)]), $money(is_int($q['discount_minor']) ? -$q['discount_minor'] : 0)], false, $rtl);
        }
        $gross = $q['gross_minor'] ?? null;
        $this->row($totals, [$t('quotes:document.net_total'), $money($q['net_minor'] ?? 0)], $gross === null, $rtl);
        if ($gross !== null) {
            foreach (array_filter(self::map($q['groups'] ?? null), is_array(...)) as $group) {
                $this->row($totals, [$t('quotes:document.tax_on', ['rate' => $percent($group['rate_ppm'] ?? 0), 'net' => $money($group['net_minor'] ?? 0)]), $money($group['tax_minor'] ?? 0)], false, $rtl);
            }
            $this->row($totals, [$t('quotes:document.gross_total'), $money($gross)], true, $rtl);
        }
        $section->addTextBreak();
        if ($gross === null) {
            $line($t('quotes:document.plus_tax'));
        }
        foreach (array_filter(self::map($q['notices'] ?? null), is_string(...)) as $notice) {
            $line(self::clean($notice));
        }
        $block(self::text($q, 'closing'));
        $section->addTextBreak();
        $files = array_filter(self::map($q['files'] ?? null), is_array(...));
        if ($files !== []) {
            $line($t('quotes:files.on_document'), ['bold' => true]);
            foreach ($files as $file) {
                $line($iso(self::clean(self::text($file, 'name'))));
            }
            $section->addTextBreak();
        }
        $line(implode(' | ', array_filter([
            $iso(self::text($seller, 'contact')), self::text($seller, 'tax_number') === '' ? '' : $t('quotes:document.tax_number').': '.$iso(self::text($seller, 'tax_number')),
            self::text($seller, 'vat_id') === '' ? '' : $t('quotes:document.vat_id').': '.$iso(self::text($seller, 'vat_id')),
            ...array_map($iso, self::registry($seller, $t)),
        ])), ['size' => 7.5]);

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

    /** @param list<string> $cells */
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

    /**
     * The register data and the managing directors of the seller as lines, as on the invoice.
     *
     * @param  array<array-key, mixed>  $seller
     * @param  callable(string): string  $t
     * @return list<string>
     */
    public static function registry(array $seller, callable $t): array
    {
        $lines = [];
        foreach (['register_number', 'register_court', 'directors'] as $key) {
            $value = $seller[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $lines[] = $t("quotes:document.{$key}").': '.$value;
            }
        }

        return $lines;
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string
    {
        return is_scalar($data[$key] ?? null) ? self::clean((string) $data[$key]) : '';
    }

    /** Characters XML does not know are dropped. */
    private static function clean(string $text): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text);
    }
}
