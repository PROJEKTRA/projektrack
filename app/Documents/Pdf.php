<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Documents;

use App\I18n\Countries;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Locale;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use NumberFormatter;

/**
 * A Blade view as PDF in the language of the document, without any service
 * outside PHP (S-0954, S-0964). Right to left languages are mirrored.
 */
final class Pdf
{
    /** Tells readers that the file holds an e-invoice (Factur-X 1.0, profile EN 16931). */
    private const string FACTUR_X = <<<'XML'
        <rdf:Description rdf:about="" xmlns:fx="urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#">
          <fx:DocumentType>INVOICE</fx:DocumentType><fx:DocumentFileName>factur-x.xml</fx:DocumentFileName><fx:Version>1.0</fx:Version><fx:ConformanceLevel>EN 16931</fx:ConformanceLevel>
        </rdf:Description>
        <rdf:Description rdf:about="" xmlns:pdfaExtension="http://www.aiim.org/pdfa/ns/extension/" xmlns:pdfaSchema="http://www.aiim.org/pdfa/ns/schema#" xmlns:pdfaProperty="http://www.aiim.org/pdfa/ns/property#">
          <pdfaExtension:schemas><rdf:Bag><rdf:li rdf:parseType="Resource">
            <pdfaSchema:schema>Factur-X PDFA Extension Schema</pdfaSchema:schema><pdfaSchema:namespaceURI>urn:factur-x:pdfa:CrossIndustryDocument:invoice:1p0#</pdfaSchema:namespaceURI><pdfaSchema:prefix>fx</pdfaSchema:prefix>
            <pdfaSchema:property><rdf:Seq>
              <rdf:li rdf:parseType="Resource"><pdfaProperty:name>DocumentFileName</pdfaProperty:name><pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category><pdfaProperty:description>name of the embedded XML invoice file</pdfaProperty:description></rdf:li>
              <rdf:li rdf:parseType="Resource"><pdfaProperty:name>DocumentType</pdfaProperty:name><pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category><pdfaProperty:description>INVOICE</pdfaProperty:description></rdf:li>
              <rdf:li rdf:parseType="Resource"><pdfaProperty:name>Version</pdfaProperty:name><pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category><pdfaProperty:description>version of the XML data</pdfaProperty:description></rdf:li>
              <rdf:li rdf:parseType="Resource"><pdfaProperty:name>ConformanceLevel</pdfaProperty:name><pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category><pdfaProperty:description>conformance level of the XML data</pdfaProperty:description></rdf:li>
            </rdf:Seq></pdfaSchema:property>
          </rdf:li></rdf:Bag></pdfaExtension:schemas>
        </rdf:Description>
        XML;

    public function __construct(
        private readonly Strings $strings,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * The texts of a document as they are now, to seal them with it.
     *
     * @param  list<string>  $prefixes
     * @return array<string, string> identifier => message; missing texts are left out
     */
    public function labels(array $prefixes, string $locale): array
    {
        $labels = [];
        foreach (array_keys($this->strings->catalogMessages('en')) as $id) {
            if (array_any($prefixes, fn (string $p): bool => str_starts_with($id, $p))) {
                $found = $this->strings->resolve($id, [$locale], false);
                if ($found !== null) {
                    $labels[$id] = $found[0];
                }
            }
        }

        return $labels;
    }

    /**
     * Whether the language has every text of the document, so no other language slips in.
     * A preview or a copy of one has none: nobody has read the texts (S-1773).
     *
     * @param  list<string>  $prefixes
     */
    public function speaks(array $prefixes, string $locale): bool
    {
        return ! app(TenantLanguages::class)->locales()->isDraft($locale)
            && count($this->labels($prefixes, $locale)) === count($this->labels($prefixes, 'en'));
    }

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     * @param  array<array-key, mixed>  $labels  sealed texts; others are read now
     * @param  string|null  $paper  a size the PDF library knows, "-L" for landscape; the usual one of the country when left out
     * @param  string  $font  a font the PDF library ships
     * @param  bool  $ownFooter  the view sets its own page footer; the margin grows with it
     */
    public function render(string $view, array $data, string $locale, string $title, array $labels = [], ?string $formatLocale = null, ?string $facturX = null, ?string $paper = null, string $font = 'dejavusans', ?string $watermark = null, bool $ownFooter = false): string
    {
        // US Letter where it is the usual paper (PRD-US-01).
        $paper ??= in_array($this->tenant->current()->country_code, ['US', 'CA'], true) ? 'Letter' : 'A4';
        $format = $formatLocale === null ? $this->format($locale) : new RegionalFormat($formatLocale, $this->tenant->current()->timezone, Formats::datePattern($formatLocale));
        // Numbers in texts with the digits of the document format, as all other numbers (SEC-24); its plural rules only for the same language.
        $numbers = Locale::getPrimaryLanguage($format->locale) === Locale::getPrimaryLanguage($locale) ? $format->locale : $locale;
        $temp = storage_path('framework/pdf');
        File::ensureDirectoryExists($temp, 0700);
        $html = View::make($view, [
            ...$data,
            'format' => $format,
            'dir' => $this->strings->direction($locale),
            // The PDF library does not know "end".
            'end' => $this->strings->direction($locale) === 'rtl' ? 'left' : 'right',
            't' => function (string $id, array $args = []) use ($labels, $locale, $numbers): string {
                /** @var array<string, mixed> $args */
                $sealed = $labels[$id] ?? null;
                $found = is_string($sealed) ? [$sealed, $locale] : $this->strings->resolve($id, $this->strings->chain($locale));
                if ($found === null) {
                    return $this->strings->get($id, $args, $locale);
                }

                // A text from a fallback language keeps the plural rules of that language.
                return $this->strings->format($id, $found[0], $args, $found[1] === $locale ? $numbers : $found[1]) ?? (is_string($sealed) ? $sealed : $this->strings->get($id, $args, $locale));
            },
            'decimal' => fn (string $value, int $least = 2): string => self::decimal($value, $least, $format->locale),
            // A country as its name in the document language, the code if none is known.
            'country' => fn (string $code): string => Countries::name($code, $locale),
            'hours' => fn (int $minutes): string => ($minutes < 0 ? '-' : '').intdiv(abs($minutes), 60).':'.sprintf('%02d', abs($minutes) % 60),
            // Names, numbers and other values isolated in a right to left document, so Latin text keeps its order (QA-13).
            'bidi' => fn (?string $text): HtmlString => new HtmlString($this->strings->direction($locale) === 'rtl' && ($text ?? '') !== '' ? '<bdi>'.e($text).'</bdi>' : e($text ?? '')),
            // The same for a value inside a sentence, as Unicode isolates (FSI ... PDI) in the text (QA-37).
            'isolate' => fn (?string $text): string => $this->strings->direction($locale) === 'rtl' && ($text ?? '') !== '' ? "\u{2068}{$text}\u{2069}" : ($text ?? ''),
        ])->render();

        $pdf = new Mpdf(['tempDir' => $temp, 'format' => $paper, 'default_font' => $font, 'exposeVersion' => false, 'margin_top' => 18, 'margin_bottom' => 22, 'autoScriptToLang' => true, ...($ownFooter ? ['setAutoBottomMargin' => 'stretch'] : []), 'autoLangToFont' => true, ...($facturX === null ? [] : ['PDFA' => true, 'PDFAauto' => true, 'PDFAversion' => '3-B'])]);
        if ($facturX !== null) {
            $pdf->SetAssociatedFiles([['name' => 'factur-x.xml', 'mime' => 'text/xml', 'description' => 'Factur-X', 'AFRelationship' => 'Alternative', 'content' => $facturX]]);
            $pdf->SetAdditionalXmpRdf(self::FACTUR_X);
        }
        $pdf->SetTitle($title);
        // The product name stays out of the file.
        $pdf->SetCreator('');
        $pdf->SetDirectionality($this->strings->direction($locale));
        // A view with a footer of its own (htmlpagefooter) numbers its pages there.
        if (! $ownFooter) {
            $pdf->SetFooter('{PAGENO} / {nbpg}');
        }
        // A mark across every page, for a document that is not final (a draft).
        if ($watermark !== null) {
            $pdf->watermark_font = $font;
            $pdf->SetWatermarkText($watermark, 0.12);
            $pdf->showWatermarkText = true;
        }
        // The library refuses a text longer than this limit of PHP.
        $limit = ini_set('pcre.backtrack_limit', (string) max((int) ini_get('pcre.backtrack_limit'), strlen($html) + 1));
        try {
            $pdf->WriteHTML($html);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        /** @var string $bytes */
        $bytes = $pdf->Output('', Destination::STRING_RETURN);

        return $bytes;
    }

    public function format(string $locale): RegionalFormat
    {
        $format = self::documentDigits(Formats::defaultFor($locale));

        return new RegionalFormat($format, $this->tenant->current()->timezone, Formats::datePattern($format));
    }

    /**
     * The regional format with the digits of documents (config i18n.document_digits,
     * QA-12), for example "ar-SA-u-nu-latn"; unchanged where the language writes them anyway.
     */
    public static function documentDigits(string $format): string
    {
        $digits = config('i18n.document_digits');
        if (! is_string($digits) || preg_match('/^[a-z0-9]{3,8}$/', $digits) !== 1 || str_contains($format, '-u-')) {
            return $format;
        }
        $zero = fn (string $locale): string => (string) (new NumberFormatter($locale, NumberFormatter::DECIMAL))->getSymbol(NumberFormatter::ZERO_DIGIT_SYMBOL);
        $withDigits = "{$format}-u-nu-{$digits}";

        return $zero($format) === $zero($withDigits) ? $format : $withDigits;
    }

    /** A decimal string with the separator of the language; never through a float. */
    public static function decimal(string $value, int $least, string $locale): string
    {
        [$whole, $fraction] = [...explode('.', $value, 2), ''];
        $fraction = str_pad(rtrim($fraction, '0'), $least, '0');
        $symbols = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $separator = $symbols->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        $whole = (string) preg_replace('/(?<=\d)(?=(\d{3})+\z)/', $symbols->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL), $whole);

        return $fraction === '' ? $whole : $whole.$separator.$fraction;
    }
}
