<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use App\Support\Lists;

/** What becomes of the notes on mailed reports: when a contact asks, and after a year (S-1837). */
final readonly class ReportDeliveries implements ContactRecords
{
    public const int ADDRESS_DAYS = 365;

    public function __construct(private AuditLog $audit) {}

    public function area(): string
    {
        return 'service_reports';
    }

    public function label(): string
    {
        return __('service_reports:title');
    }

    public function export(string $email): array
    {
        $sent = OneAddress::rows(ReportDelivery::query(), 'recipient', $email);
        $reports = ServiceReport::query()->whereIn('id', Lists::strings($sent->pluck('service_report_id')))->get(['id', 'tenant_id', 'number', 'version'])->keyBy('id');

        return ['sent' => array_values($sent->map(fn (ReportDelivery $d): array => ['report' => $reports->get($d->service_report_id)?->label(), 'at' => $d->created_at?->toIso8601ZuluString(), 'status' => $d->status])->all())];
    }

    public function forget(string $email): void
    {
        $ids = OneAddress::rows(ReportDelivery::query(), 'recipient', $email)->modelKeys();
        // What still waits has nobody to go to any more.
        ReportDelivery::query()->whereIn('id', $ids)->where('status', 'queued')->update(['status' => 'failed']);
        ReportDelivery::query()->whereIn('id', $ids)->update(['recipient' => ReportDelivery::ERASED]);
    }

    /** That a report went out and when stays; the address goes. */
    public function prune(): int
    {
        $count = ReportDelivery::query()->where('recipient', '!=', ReportDelivery::ERASED)->where('created_at', '<', now()->subDays(self::ADDRESS_DAYS))->update(['recipient' => ReportDelivery::ERASED]);
        if ($count > 0) {
            $this->audit->record('service_reports.deliveries_pruned', null, ['recipients' => $count]);
        }

        return $count;
    }
}
