<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Branding\Brand;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Strings;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Modules\Invoices\Contracts\DocumentBasis;
use RuntimeException;

/**
 * The files of a report. A report that is not approved is rendered on each
 * download; an approved one serves the files stored at its approval, checked
 * against their SHA-256 (S-0957). Private disk, one folder per tenant, a
 * random name that says nothing about the report. A stored file is deleted only
 * when the approval that wrote it fails.
 */
final class ReportFiles
{
    public const array FORMATS = ['pdf', 'docx', 'xlsx', 'csv'];

    public const string DISK = 'local';

    public function __construct(
        private readonly Pdf $pdf,
        private readonly Brand $brand,
        private readonly ReportSheet $sheet,
        private readonly ReportDoc $doc,
        private readonly Strings $strings,
        private readonly AuditLog $audit,
        private readonly ReportTemplates $templates,
    ) {}

    public function bytes(ServiceReport $report, string $format, ?User $actor = null): string
    {
        if ($report->approved_at === null) {
            return $this->render($report, $format);
        }
        $file = ServiceReportFile::query()->where('service_report_id', $report->id)->where('format', $format)->first();
        $bytes = $file === null ? null : Storage::disk($file->disk)->get($file->path);
        if ($file === null || $bytes === null || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
            $this->audit->record('service_reports.file_mismatch', $report, ['number' => $report->number, 'version' => $report->version, 'format' => $format, 'expected' => $file?->sha256], $actor);
            throw new LogicException("The stored {$format} of {$report->label()} is missing or was changed.");
        }

        return $bytes;
    }

    /**
     * Render every format once and store it unchanged, inside the transaction of the approval.
     *
     * @param  list<string>  $written  paths written, for the approval to delete them when it fails
     * @return array<string, string> format => SHA-256
     */
    public function keep(ServiceReport $report, array &$written): array
    {
        $hashes = [];
        foreach (self::FORMATS as $format) {
            $bytes = $this->render($report, $format);
            $path = 'service-reports/'.$report->tenant_id.'/'.bin2hex(random_bytes(20));
            $written[] = $path;
            if (! Storage::disk(self::DISK)->put($path, $bytes, ['visibility' => 'private'])) {
                throw new RuntimeException("The {$format} of {$report->label()} could not be stored.");
            }
            $file = ServiceReportFile::query()->create(['service_report_id' => $report->id, 'format' => $format, 'disk' => self::DISK, 'path' => $path, 'sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes)]);
            $hashes[$format] = $file->sha256;
        }

        return $hashes;
    }

    /** @param list<string> $paths files of an approval that failed */
    public function forget(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(self::DISK)->delete($paths);
        }
    }

    /** A report that is not generated yet, as the PDF it would be, under its mark (S-1703). Nothing is stored. */
    public function draft(ServiceReport $report): string
    {
        return $this->renderPdf($report, $report->number);
    }

    public function render(ServiceReport $report, string $format): string
    {
        return match ($format) {
            'pdf' => $this->renderPdf($report),
            'xlsx' => $this->sheet->render($report),
            'docx' => $this->doc->render($report),
            'csv' => $this->renderCsv($report),
            default => throw new LogicException("Unknown format {$format}."),
        };
    }

    private function renderPdf(ServiceReport $report, ?string $mark = null): string
    {
        $content = $report->content();
        $format = $content['format'] ?? null;
        // The tenant logo as it is now, embedded: the PDF library never fetches a URL.
        $image = $this->brand->logoImage();
        $logo = $image === null ? null : "data:{$image['mime']};base64,".base64_encode($image['bytes']);

        $labels = is_array($content['labels'] ?? null) ? $content['labels'] : [];
        // The look of the customer (S-1853), else the design of the company (S-1704), only while invoicing is on. The stored PDF of an approval keeps it.
        $basis = app(TenantModules::class)->isEnabled('invoices') ? app(DocumentBasis::class) : null;
        $customer = $basis === null ? null : $this->templates->customerOf($report);
        $design = $basis?->design(DocumentBasis::REPORTS, $customer);
        $seller = $basis?->seller();
        // A footer without the data of the company would be an empty block.
        $footer = $seller !== null && ($seller['name'] !== '' || isset($design['footer_line']));
        if ($footer) {
            $labels += $basis->footerLabels($report->locale);
        }

        return $this->pdf->render('service_reports::report', ['r' => $content, 'amounts' => $report->with_amounts, 'logo' => $logo, 'groups' => $report->with_amounts ? $report->rateGroups() : [], 'design' => $design, 'colors' => $basis?->colors(DocumentBasis::REPORTS, $customer), 'seller' => $footer ? $seller : null], $report->locale, $report->label(), $labels, is_string($format) ? $format : null, font: $design['font'] ?? 'dejavusans', watermark: $mark, ownFooter: $footer);
    }

    private function renderCsv(ServiceReport $report): string
    {
        $content = $report->content();
        // One over several projects says of each row which it is.
        $columns = ReportLook::columns($content);
        $head = ['date', ...array_intersect(['user'], $columns), ...(isset($content['project_amounts']) ? ['project'] : []), ...array_values(array_diff($columns, ['user'])), 'minutes', 'description', ...($report->with_amounts ? ['rate', 'currency', 'amount'] : [])];
        $out = [array_map(fn (string $c): string => $this->strings->get("service_reports:column.{$c}", [], $report->locale), $head)];
        foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $line) {
            if (is_array($line)) {
                $minor = $line['amount_minor'] ?? null;
                $currency = $line['currency'] ?? null;
                $line['amount'] = is_int($minor) && is_string($currency) ? Amount::decimal($minor, $currency) : '';
                $out[] = array_map(fn (string $c): string => self::cell($line[$c] ?? ''), $head);
            }
        }
        // What the report does not show, as in the other files, and that one on a person is for the inside (S-1827).
        $person = is_array($content['scope'] ?? null) && ($content['scope']['kind'] ?? null) === 'person';
        foreach (['unvalued' => $content['unvalued'] ?? 0, $person ? 'left_out_person' : 'left_out' => $content['left_out'] ?? 0] as $note => $count) {
            if (is_int($count) && $count > 0) {
                $out[] = [self::cell($this->strings->get("service_reports:document.{$note}", ['count' => $count], $report->locale))];
            }
        }
        if ($person) {
            $out[] = [self::cell($this->strings->get('service_reports:document.internal', [], $report->locale))];
        }
        $csv = implode("\r\n", array_map(fn (array $row): string => implode(';', array_map(fn (string $v): string => '"'.str_replace('"', '""', $v).'"', $row)), $out))."\r\n";

        return "\xEF\xBB\xBF".$csv;
    }

    /** Text that a spreadsheet would run as a formula stays text; numbers stay numbers. */
    private static function cell(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        // Also where a program with another list separator would start a cell.
        $text = preg_replace('/([,;\t\r\n]"?)(?=[=+@\-])/', "$1'", $text) ?? '';

        return preg_match('/^[=+@\t\r]|^-(?![0-9]+(\.[0-9]+)?\z)/', $text) === 1 ? "'".$text : $text;
    }
}
