<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use App\Support\Lists;

/** Status reports sent to an address (S-1783). After a year the address goes by itself. */
final class ContactStatusReports implements ContactRecords
{
    public function area(): string
    {
        return 'status_reports';
    }

    public function label(): string
    {
        return __('projects:reports.title');
    }

    public function export(string $email): array
    {
        $sent = OneAddress::rows(StatusReportDelivery::query(), 'recipient', $email);
        $reports = StatusReport::query()->whereIn('id', Lists::strings($sent->pluck('report_id')))->get()->keyBy('id');
        $projects = Project::query()->whereIn('id', Lists::strings($reports->pluck('project_id')))->pluck('name', 'id');

        return ['sent' => array_values($sent->map(fn (StatusReportDelivery $d): array => ['project' => $projects[$reports->get($d->report_id)?->project_id] ?? null, 'at' => $d->created_at?->toIso8601ZuluString(), 'status' => $d->status, 'note' => $d->note])->all())];
    }

    public function forget(string $email): void
    {
        StatusReportDelivery::query()->whereIn('id', OneAddress::rows(StatusReportDelivery::query(), 'recipient', $email)->modelKeys())->update(['recipient' => StatusReportDelivery::ERASED, 'note' => null]);
    }
}
