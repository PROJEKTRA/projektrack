<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Backup\QueuedMails;
use App\Models\Tenant;
use App\Tenancy\TenantContext;

/** Status report mails queued when a backup was made are not sent after a restore, as quotes and invoices (BL-036). */
final class QueuedStatusReports implements QueuedMails
{
    public function __construct(private readonly TenantContext $tenants, private readonly AuditLog $audit) {}

    public function failAfterRestore(): int
    {
        $failed = 0;
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $failed += $this->tenants->run($tenant, function (): int {
                $count = StatusReportDelivery::query()->where('status', 'queued')->update(['status' => 'failed']);
                if ($count > 0) {
                    $this->audit->record('projects.status_report.deliveries_failed_by_restore', null, ['count' => $count]);
                }

                return $count;
            });
        }

        return $failed;
    }
}
