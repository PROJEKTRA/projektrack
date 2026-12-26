<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\ServiceReports\Contracts\ApprovedReports;

/** What an invoice takes from an approved report: its sealed lines, never the time as it is now (S-0961). */
final class InvoiceSource implements ApprovedReports
{
    public function __construct(private readonly ReportAccess $access) {}

    public function forInvoice(string $reportId, User $user): array
    {
        $report = ServiceReport::query()->whereKey($reportId)->lockForUpdate()->first();
        // Hidden reports look like missing ones.
        abort_if($report === null || ! $this->access->sees($user, $report), 404);
        // One invoice is for one project; a report on a person is no document for a customer (S-1827).
        if ($report->project_id === null) {
            throw ValidationException::withMessages(['report_id' => __('service_reports:errors.many_projects')]);
        }
        $content = $report->content();
        $entries = $report->entryIds();
        $refusal = match (true) {
            $report->approved_at === null => 'not_approved',
            $report->outdated_at !== null => 'invoice_outdated',
            ! self::isLast($report) => 'superseded',
            ! $report->with_amounts => 'no_amounts',
            $entries === null || ($content['unvalued'] ?? 0) !== 0 => 'unvalued',
            // The entries as they were approved, never changed since.
            ! self::approvedEntries($report) => 'entries_changed',
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::withMessages(['report_id' => __("service_reports:errors.{$refusal}")]);
        }

        $lines = [];
        // The entries were kept in the order of the rows with billable time.
        $timed = array_filter(is_array($content['lines'] ?? null) ? $content['lines'] : [], fn (mixed $l): bool => is_array($l) && ($l['minutes'] ?? 0) !== 0);
        $ids = count($timed) === count($entries) ? array_combine(array_keys($timed), $entries) : throw ValidationException::withMessages(['report_id' => __('service_reports:errors.entries_changed')]);
        foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $i => $line) {
            if (is_array($line) && is_string($line['rate'] ?? null) && is_string($line['currency'] ?? null) && is_int($line['minutes'] ?? null)) {
                $lines[] = [
                    'package' => is_string($line['package'] ?? null) ? $line['package'] : '', 'role' => is_string($line['role'] ?? null) ? $line['role'] : '',
                    'rate' => $line['rate'], 'currency' => $line['currency'], 'minutes' => $line['minutes'], 'surcharge' => is_string($line['surcharge'] ?? null) ? $line['surcharge'] : null, 'entry' => $ids[$i] ?? null,
                ];
            }
        }
        $amounts = [];
        foreach (is_array($content['amounts'] ?? null) ? $content['amounts'] : [] as $currency => $minor) {
            if (is_int($minor)) {
                $amounts[(string) $currency] = $minor;
            }
        }

        return [
            'id' => $report->id, 'number' => $report->number, 'label' => $report->label(), 'version' => $report->version, 'project_id' => $report->project_id,
            'from' => $report->period_from->toDateString(), 'to' => $report->period_to->toDateString(), 'locale' => $report->locale, 'amounts' => $amounts, 'lines' => $lines, 'entries' => $entries,
        ];
    }

    public function isCurrent(string $reportId): bool
    {
        $report = ServiceReport::query()->find($reportId);

        return $report !== null && $report->approved_at !== null && $report->outdated_at === null && self::isLast($report);
    }

    public function reference(string $reportId): array
    {
        $report = ServiceReport::query()->findOrFail($reportId);

        return ['label' => $report->label(), 'hash' => $report->content_hash];
    }

    private static function isLast(ServiceReport $report): bool
    {
        return ! ServiceReport::query()->where('number', $report->number)->where('version', '>', $report->version)->exists();
    }

    private static function approvedEntries(ServiceReport $report): bool
    {
        $approval = AuditEntry::query()->where('action', 'service_reports.approved')->where('subject_type', $report->getTable())->where('subject_id', $report->id)->orderByDesc('seq')->first();
        $hash = $approval?->contextData()['entries'] ?? null;

        return is_string($hash) && hash_equals($hash, hash('sha256', (string) $report->entries));
    }
}
