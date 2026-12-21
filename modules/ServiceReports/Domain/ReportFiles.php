<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Branding\Brand;
use App\Documents\Pdf;
use App\Domain\Money\Amount;
use App\I18n\Strings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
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

    /** The formats that printed the hour budget of a contract before it left the documents (BL-124). */
    public const array BUDGET_FORMATS = ['pdf', 'docx'];

    public function __construct(
        private readonly Pdf $pdf,
        private readonly Brand $brand,
        private readonly ReportSheet $sheet,
        private readonly ReportDoc $doc,
        private readonly Strings $strings,
        private readonly AuditLog $audit,
        private readonly Permissions $permissions,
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

    /**
     * Those of the reports whose stored PDF and Word file print an hour budget the user may not see (BL-124).
     *
     * @param  list<string>  $reportIds
     * @return array<string, true> by report id
     */
    public function closedTo(User $user, array $reportIds): array
    {
        $marked = ServiceReportFile::query()->where('shows_budget', true)->whereIn('service_report_id', $reportIds)->distinct()->pluck('service_report_id')->all();
        $closed = [];
        foreach ($marked === [] ? [] : ServiceReport::query()->whereKey($marked)->get(['id', 'tenant_id', 'project_id']) as $report) {
            if (! $this->permissions->allows($user, 'projects.budget.view', $report->project_id)) {
                $closed[$report->id] = true;
            }
        }

        return $closed;
    }

    /**
     * Run once by the upgrade, across all tenants: marks the stored files that were rendered with a budget.
     * It must run before the first approval with this code, as the upgrade does.
     */
    public static function markBudget(): void
    {
        DB::table('service_reports')->select(['id', 'snapshot'])->whereNotNull('approved_at')->chunkById(50, function ($reports): void {
            foreach ($reports as $report) {
                $content = json_decode(is_string($report->snapshot) ? $report->snapshot : '', true);
                $contracts = is_array($content) && is_array($content['contracts'] ?? null) ? $content['contracts'] : [];
                if (array_any($contracts, fn (mixed $c): bool => is_array($c) && is_int($c['budget_minutes'] ?? null))) {
                    DB::table('service_report_files')->where('service_report_id', $report->id)->whereIn('format', self::BUDGET_FORMATS)->update(['shows_budget' => true]);
                }
            }
        });
    }

    /** @param list<string> $paths files of an approval that failed */
    public function forget(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(self::DISK)->delete($paths);
        }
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

    private function renderPdf(ServiceReport $report): string
    {
        $content = $report->content();
        $format = $content['format'] ?? null;
        // The tenant logo as it is now, embedded: the PDF library never fetches a URL.
        $image = $this->brand->logoImage();
        $logo = $image === null ? null : "data:{$image['mime']};base64,".base64_encode($image['bytes']);

        return $this->pdf->render('service_reports::report', ['r' => $content, 'amounts' => $report->with_amounts, 'logo' => $logo, 'groups' => $report->with_amounts ? $report->rateGroups() : []], $report->locale, $report->label(), is_array($content['labels'] ?? null) ? $content['labels'] : [], is_string($format) ? $format : null);
    }

    private function renderCsv(ServiceReport $report): string
    {
        $content = $report->content();
        $head = ['date', 'user', 'package', 'minutes', 'description', ...($report->with_amounts ? ['rate', 'currency', 'amount'] : [])];
        $out = [array_map(fn (string $c): string => $this->strings->get("service_reports:column.{$c}", [], $report->locale), $head)];
        foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $line) {
            if (is_array($line)) {
                $minor = $line['amount_minor'] ?? null;
                $currency = $line['currency'] ?? null;
                $line['amount'] = is_int($minor) && is_string($currency) ? Amount::decimal($minor, $currency) : '';
                $out[] = array_map(fn (string $c): string => self::cell($line[$c] ?? ''), $head);
            }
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
