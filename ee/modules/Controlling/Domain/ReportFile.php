<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;
use App\I18n\Formats;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Support\NumberTable;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * A report as a file (S-2049), made for the one who gets it: a workbook with numbers or a PDF.
 *
 * @phpstan-import-type Table from Reports
 */
final readonly class ReportFile
{
    public const array FORMATS = ['xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pdf' => 'application/pdf'];

    /** More rows than this take too long on paper; the workbook takes all. */
    public const int PDF_ROWS = 2000;

    public function __construct(private Pdf $pdf, private Brand $brand, private Strings $strings, private Formats $formats, private TenantLanguages $languages, private TenantContext $tenant) {}

    /**
     * @param  Table  $table
     * @return array{name: string, mime: string, bytes: string}
     */
    public function make(array $table, string $format, User $reader, string $today): array
    {
        if ($format === 'pdf' && count($table['rows']) > self::PDF_ROWS) {
            throw ValidationException::withMessages(['format' => __('controlling:reports.too_long_for_pdf', ['rows' => self::PDF_ROWS])]);
        }
        $locale = $this->languages->official(app()->getLocale());
        $regional = $this->formats->forDocuments($reader);
        $about = [
            [__('controlling:reports.period'), $regional->day($table['from']).' - '.$regional->day($table['to'])],
            [__('controlling:cards.of_label'), $table['of'] ?? __('controlling:reports.no_filter')],
            [__('controlling:reports.made_on'), $regional->day($today)],
            [__('controlling:reports.made_for'), $reader->name],
        ];
        // First what the report is not: a file is read without the page around it.
        $notes = [$table['about'], ...($table['rows'] === [] ? [__('controlling:reports.nothing')] : []), ...$table['notes']];
        $name = str_replace('_', '-', $table['key'])."-{$table['from']}-{$table['to']}.{$format}";
        if ($format === 'xlsx') {
            $bytes = NumberTable::xlsx($table['name'], $about, $table['columns'], $table['rows'], $table['totals'], $notes, $this->strings->direction(app()->getLocale()) === 'rtl');
        } else {
            // Embedded: the PDF library never fetches a URL.
            $image = $this->brand->logoImage();
            $bytes = $this->pdf->render('controlling::report', [
                'table' => $table, 'about' => $about, 'notes' => $notes, 'logo' => $image === null ? null : "data:{$image['mime']};base64,".base64_encode($image['bytes']),
            ], $locale, $table['name'], formatLocale: $regional->locale, paper: in_array($this->tenant->current()->country_code, ['US', 'CA'], true) ? 'Letter-L' : 'A4-L');
        }

        return ['name' => $name, 'mime' => self::FORMATS[$format] ?? self::FORMATS['pdf'], 'bytes' => $bytes];
    }
}
