<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Audit\AuditLog;
use App\Backup\QueuedMails;
use App\Models\Tenant;
use App\Tenancy\TenantContext;

/**
 * Rules that waited when a backup was made do not go on after it is restored:
 * their steps may have been taken since.
 */
final class WaitingRuns implements QueuedMails
{
    public function __construct(private readonly TenantContext $tenants, private readonly AuditLog $audit) {}

    public function failAfterRestore(): int
    {
        $stopped = 0;
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $stopped += $this->tenants->run($tenant, function (): int {
                $count = Run::query()->whereIn('status', ['waiting', 'running'])->update(['status' => 'stopped', 'state' => null, 'wake' => null, 'resume_at' => null, 'finished_at' => now()]);
                if ($count > 0) {
                    $this->audit->record('automation.runs_stopped_by_restore', null, ['count' => $count]);
                }

                return $count;
            });
        }

        return $stopped;
    }
}
