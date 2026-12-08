<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\ServiceReports\Contracts\ApprovedReports;

/** What an invoice takes from an approved report: its sealed lines, never the time as it is now (S-0961). */
final class InvoiceSource implements ApprovedReports
{
    public function __construct(private readonly Permissions $permissions) {}

    public function forInvoice(string $reportId, User $user): array
    {
        $report = ServiceReport::query()->whereKey($reportId)->lockForUpdate()->first();
        // Hidden reports look like missing ones.
        abort_if($report === null || ! $this->permissions->allows($user, 'service_reports.view', $report->project_id)
            || ($report->with_amounts && ! $this->permissions->allows($user, 'service_reports.view_amounts', $report->project_id)), 404);
        $content = $report->content();
        $entries = $report->entryIds();
        $refusal = match (true) {
            $report->approved_at === null => 'not_approved',
            $report->outdated_at !== null => 'invoice_outdated',
            ! $report->with_amounts => 'no_amounts',
            $entries === null || ($content['unvalued'] ?? 0) !== 0 => 'unvalued',
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::withMessages(['report_id' => __("service_reports:errors.{$refusal}")]);
        }

        $lines = [];
        foreach (is_array($content['lines'] ?? null) ? $content['lines'] : [] as $line) {
            if (is_array($line) && is_string($line['rate'] ?? null) && is_string($line['currency'] ?? null) && is_int($line['minutes'] ?? null)) {
                $lines[] = [
                    'package' => is_string($line['package'] ?? null) ? $line['package'] : '', 'role' => is_string($line['role'] ?? null) ? $line['role'] : '',
                    'rate' => $line['rate'], 'currency' => $line['currency'], 'minutes' => $line['minutes'],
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
            'from' => $report->period_from->toDateString(), 'to' => $report->period_to->toDateString(), 'amounts' => $amounts, 'lines' => $lines, 'entries' => $entries,
        ];
    }
}
