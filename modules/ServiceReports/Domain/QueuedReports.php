<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\ServiceReports\Domain;

use App\Audit\AuditLog;
use App\Backup\QueuedMails;
use App\Models\Tenant;
use App\Tenancy\TenantContext;

/** Mails with reports that waited when a backup was made are not sent after its restore (BL-036). */
final readonly class QueuedReports implements QueuedMails
{
    public function __construct(private TenantContext $tenants, private AuditLog $audit) {}

    public function failAfterRestore(): int
    {
        $failed = 0;
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $failed += $this->tenants->run($tenant, function (): int {
                $count = ReportDelivery::query()->where('status', 'queued')->update(['status' => 'failed']);
                if ($count > 0) {
                    $this->audit->record('service_reports.deliveries_failed_by_restore', null, ['count' => $count]);
                }

                return $count;
            });
        }

        return $failed;
    }
}
