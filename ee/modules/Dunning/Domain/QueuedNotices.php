<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Audit\AuditLog;
use App\Backup\QueuedMails;
use App\Models\Tenant;
use App\Tenancy\TenantContext;

/**
 * Reminders that waited when a backup was made are not sent after it is
 * restored: they may have gone out, or been paid, since.
 */
final class QueuedNotices implements QueuedMails
{
    public function __construct(private readonly TenantContext $tenants, private readonly AuditLog $audit) {}

    public function failAfterRestore(): int
    {
        $failed = 0;
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $failed += $this->tenants->run($tenant, function (): int {
                $count = DunningDelivery::query()->where('status', 'queued')->update(['status' => 'failed']);
                if ($count > 0) {
                    $this->audit->record('dunning.deliveries_failed_by_restore', null, ['count' => $count]);
                }

                return $count;
            });
        }

        return $failed;
    }
}
