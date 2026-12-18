<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;

/**
 * How long a delivery of a status report keeps words and addresses of people:
 * the note for 90 days, the address of the recipient for 365 days. What stays
 * is that a mail of this report went out, and when. The audit log holds counts.
 */
final class StatusReportRetention
{
    public const int NOTE_DAYS = 90;

    public const int ADDRESS_DAYS = 365;

    public function __construct(private readonly AuditLog $audit) {}

    /** @return array{notes: int, recipients: int} */
    public function prune(): array
    {
        $notes = StatusReportDelivery::query()->whereNotNull('note')->where('created_at', '<', now()->subDays(self::NOTE_DAYS))->update(['note' => null]);
        $recipients = StatusReportDelivery::query()->where('recipient', '!=', StatusReportDelivery::ERASED)->where('created_at', '<', now()->subDays(self::ADDRESS_DAYS))->update(['recipient' => StatusReportDelivery::ERASED]);
        if ($notes + $recipients > 0) {
            $this->audit->record('projects.status_report.deliveries_pruned', null, ['notes' => $notes, 'recipients' => $recipients]);
        }

        return ['notes' => $notes, 'recipients' => $recipients];
    }
}
