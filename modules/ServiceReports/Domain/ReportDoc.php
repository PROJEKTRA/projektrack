<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Branding\Brand;
use App\Documents\Pdf;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Writer\Word2007;

/**
 * A service report as a Word document (S-0955, built-in template). It shows
 * the sealed content; the PDF stays the reference.
 */
final class ReportDoc
{
    public function __construct(
        private readonly Strings $strings,
        private readonly Pdf $pdf,
        private readonly TenantContext $tenant,
        private readonly Brand $brand,
    ) {}

    public function render(ServiceReport $report): string
    {
        Settings::setOutputEscapingEnabled(true);
        $c = $report->content();
        $labels = is_array($c['labels'] ?? null) ? $c['labels'] : [];
        $t = fn (string $id): string => is_string($labels[$id] ?? null) ? $labels[$id] : $this->strings->get($id, [], $report->locale);
        $counted = fn (string $id, int $count): string => is_string($labels[$id] ?? null) ? ($this->strings->format($id, $labels[$id], ['count' => $count], $report->locale) ?? '') : $this->strings->get($id, ['count' => $count], $report->locale);
        // What the report does not show (S-1827): time without a rate, and projects its author may not use.
        $missing = array_filter(['unvalued' => $report->with_amounts ? $c['unvalued'] ?? 0 : 0, (is_array($c['scope'] ?? null) && ($c['scope']['kind'] ?? null) === 'person' ? 'left_out_person' : 'left_out') => $c['left_out'] ?? 0], fn (mixed $n): bool => is_int($n) && $n > 0);
        $format = is_string($c['format'] ?? null) ? new RegionalFormat($c['format'], $this->tenant->current()->timezone, Formats::datePattern($c['format'])) : $this->pdf->format($report->locale);
        $rtl = $this->strings->direction($report->locale) === 'rtl';

        $word = new PhpWord;
        $word->getDocInfo()->setCreator('')->setLastModifiedBy('')->setTitle($report->number);
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize(9);
        $section = $word->addSection(['bidi' => $rtl]);
        // The tenant logo, embedded (S-0954); the Word library knows PNG and JPEG, so WebP becomes PNG.
        $logo = $this->brand->logoImage();
        $bytes = $logo === null ? null : match ($logo['mime']) {
            'image/png', 'image/jpeg' => $logo['bytes'],
            'image/webp' => self::png($logo['bytes']),
            default => null,
        };
        if ($bytes !== null) {
            $section->addImage($bytes, ['height' => 40]);
        }
        $this->line($section, $t('service_reports:document.title'), ' ', $report->number, $rtl, ['size' => 16, 'bold' => true]);
        $scope = is_array($c['scope'] ?? null) ? $c['scope'] : [];
        // A report on a person is for the inside: it names no customer and nobody signs it (S-1827).
        $inside = ($scope['kind'] ?? null) === 'person';
        if ($inside) {
            $section->addText($t('service_reports:document.internal'), ['bold' => true, 'rtl' => $rtl], ['bidi' => $rtl]);
        }
        $several = is_array($c['totals'] ?? null) && is_array($c['totals']['project'] ?? null) ? implode(', ', array_map(strval(...), array_keys($c['totals']['project']))) : '';
        foreach (['from' => self::text($c, 'seller'), ...($inside ? [] : ['customer' => self::text($c, 'company')]), 'project' => self::text($c, 'project') ?: $several, 'period' => $format->day(self::text($c, 'from')).' - '.$format->day(self::text($c, 'to'))] as $key => $value) {
            $this->line($section, $t("service_reports:document.{$key}"), ': ', $value, $rtl);
        }
        // The preset and the contracts (S-0953), without their budget (BL-124); reports sealed before have neither.
        if (in_array($scope['kind'] ?? null, ['work_package', 'user', 'person'], true) && self::text($scope, 'name') !== '') {
            $this->line($section, $t($scope['kind'] !== 'work_package' ? 'service_reports:column.user' : 'service_reports:column.package'), ': ', self::text($scope, 'name'), $rtl);
        }
        foreach (is_array($c['contracts'] ?? null) ? $c['contracts'] : [] as $contract) {
            if (! is_array($contract)) {
                continue;
            }
            $this->line($section, $t('service_reports:document.contract'), ': ', self::text($contract, 'number'), $rtl);
        }
        $section->addTextBreak();

        $columns = ReportLook::columns($c);
        // What the rows are grouped by stands above them (S-1840).
        $shown = array_values(array_diff($columns, [ReportLook::of($c)['group']]));
        $numbers = count($shown) + 2;
        $heads = ['date', ...$shown, 'description', 'hours', ...($report->with_amounts ? ['rate', 'amount'] : [])];
        $table = $this->table($section, $rtl);
        $this->row($table, array_map(fn (string $h): string => $t("service_reports:column.{$h}"), $heads), true, $rtl, $numbers);
        foreach (ReportLook::rows($c) as $line) {
            if (isset($line['heading'])) {
                $this->row($table, [self::text($line, 'heading'), self::hours($line['minutes'] ?? 0), ...($report->with_amounts ? ['', ''] : [])], true, $rtl, 1, $numbers);
            } else {
                $minor = $line['amount_minor'] ?? null;
                $currency = $line['currency'] ?? null;
                $cells = [$format->day(self::text($line, 'date')), ...array_map(fn (string $k): string => self::text($line, $k), $shown), self::text($line, 'description'), self::hours($line['minutes'] ?? 0)];
                $this->row($table, $report->with_amounts ? [...$cells, self::text($line, 'rate') === '' ? '' : Pdf::decimal(self::text($line, 'rate'), 2, $format->locale), is_int($minor) && is_string($currency) ? $format->money($minor, $currency) : ''] : $cells, false, $rtl, $numbers);
            }
        }
        // The basis of the amount, as in the PDF: rounded once per work package and rate.
        $groups = $report->with_amounts ? $report->rateGroups() : [];
        if ($groups !== []) {
            $section->addText($t('service_reports:document.row_amounts'), ['rtl' => $rtl], ['bidi' => $rtl]);
            $table = $this->table($section, $rtl);
            $this->row($table, [$t('service_reports:document.per_package_rate'), $t('service_reports:column.hours'), $t('service_reports:column.rate'), $t('service_reports:column.amount')], true, $rtl);
            foreach ($groups as $group) {
                $this->row($table, [$group['package'], self::hours($group['minutes']), Pdf::decimal($group['rate'], 2, $format->locale), $format->money($group['amount_minor'], $group['currency'])], false, $rtl);
            }
        }
        foreach (['project', 'package', 'user', 'role', 'category'] as $by) {
            $totals = is_array($c['totals'] ?? null) && is_array($c['totals'][$by] ?? null) ? $c['totals'][$by] : null;
            // Reports sealed before the totals per job role and service category have none; what is left out has none either.
            if (($totals === null && in_array($by, ['project', 'role', 'category'], true)) || (in_array($by, ['user', 'package'], true) && ! in_array($by, $columns, true))) {
                continue;
            }
            $section->addTextBreak();
            $table = $this->table($section, $rtl);
            $this->row($table, [$t("service_reports:document.per_{$by}"), $t('service_reports:column.hours'), ...($by === 'project' && $report->with_amounts ? [$t('service_reports:column.amount')] : [])], true, $rtl);
            $totals ??= [];
            foreach ($totals as $name => $minutes) {
                $this->row($table, [(string) $name, self::hours($minutes), ...($by === 'project' && $report->with_amounts ? [self::amounts($c, (string) $name, $format)] : [])], false, $rtl);
            }
            $this->row($table, [$t('service_reports:document.total'), self::hours($c['minutes'] ?? 0), ...($by === 'project' && $report->with_amounts ? [''] : [])], true, $rtl);
        }
        foreach (is_array($c['amounts'] ?? null) ? $c['amounts'] : [] as $currency => $minor) {
            if (is_int($minor)) {
                $this->line($section, $t('service_reports:document.amount'), ': ', $format->money($minor, (string) $currency), $rtl, ['bold' => true]);
            }
        }
        foreach ($missing as $what => $count) {
            $section->addText($counted("service_reports:document.{$what}", $count), ['rtl' => $rtl], ['bidi' => $rtl]);
        }
        if (! $inside) {
            $section->addTextBreak(3);
            $sign = $section->addTable(['bidiVisual' => $rtl, 'width' => 5000, 'unit' => 'pct']);
            foreach ([['____________________________', '____________________________'], [self::text($c, 'seller'), self::text($c, 'company')]] as $cells) {
                $this->row($sign, $cells, false, $rtl, 2);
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

    /**
     * The amounts of one project of a report over several, one for each currency (S-1827).
     *
     * @param  array<array-key, mixed>  $content
     */
    private static function amounts(array $content, string $project, RegionalFormat $format): string
    {
        $all = is_array($content['project_amounts'] ?? null) ? $content['project_amounts'] : [];
        $parts = [];
        foreach (is_array($all[$project] ?? null) ? $all[$project] : [] as $currency => $minor) {
            $parts[] = is_int($minor) ? $format->money($minor, (string) $currency) : '';
        }

        return implode(' · ', $parts);
    }

    private function table(Section $section, bool $rtl): Table
    {
        return $section->addTable(['borderSize' => 4, 'borderColor' => 'CCCCCC', 'cellMargin' => 60, 'bidiVisual' => $rtl, 'width' => 5000, 'unit' => 'pct']);
    }

    /**
     * @param  list<string>  $cells
     * @param  int  $numbers  from this column on numbers stand at the end
     * @param  int  $first  over how many columns the first cell goes
     */
    private function row(Table $table, array $cells, bool $bold, bool $rtl, int $numbers = 1, int $first = 1): void
    {
        $table->addRow(null, ['cantSplit' => true]);
        foreach ($cells as $i => $text) {
            // A run marked right to left lays out its punctuation right to left: Latin text and numbers keep their order without the mark (QA-13).
            $table->addCell(null, $i === 0 && $first > 1 ? ['gridSpan' => $first] : [])->addText($text, ['bold' => $bold, 'rtl' => $rtl && self::rightToLeft($text)], ['bidi' => $rtl, 'spaceAfter' => 0, 'alignment' => $i >= $numbers ? Jc::END : Jc::START]);
        }
    }

    /**
     * A label and its value in one paragraph. In a right to left document the value is a
     * run of its own, with the direction of its first letter, as a browser isolates it (QA-13).
     *
     * @param  array<string, mixed>  $font
     */
    private function line(Section $section, string $label, string $separator, string $value, bool $rtl, array $font = []): void
    {
        if (! $rtl) {
            $section->addText($label.$separator.$value, ['rtl' => false, ...$font], ['bidi' => false]);

            return;
        }
        $run = $section->addTextRun(['bidi' => true]);
        $run->addText($label.$separator, ['rtl' => true, ...$font]);
        $run->addText($value, ['rtl' => self::rightToLeft($value), ...$font]);
    }

    /** Whether the first letter of the text is of a right to left script; text without letters is not. */
    private static function rightToLeft(string $text): bool
    {
        return preg_match('/\p{L}/u', $text, $first) === 1 && preg_match('/^[\p{Arabic}\p{Hebrew}\p{Syriac}\p{Thaana}\p{Nko}]$/u', $first[0]) === 1;
    }

    /** An image as PNG; logos are small and were re-encoded on upload. Null if it cannot be read. */
    private static function png(string $bytes): ?string
    {
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if ($image === false) {
            return null;
        }
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    private static function hours(mixed $minutes): string
    {
        $value = is_int($minutes) ? $minutes : 0;

        return ($value < 0 ? '-' : '').intdiv(abs($value), 60).':'.sprintf('%02d', abs($value) % 60);
    }
}
