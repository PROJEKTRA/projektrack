<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Audit\AuditLog;
use App\Backup\QueuedMails;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Report mails that waited when a backup was made are not sent after a restore, nor those of times that are over since (BL-036). */
final class QueuedReports implements QueuedMails
{
    public function __construct(private readonly TenantContext $tenants, private readonly AuditLog $audit, private readonly Schedules $schedules) {}

    public function failAfterRestore(): int
    {
        $failed = 0;
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $failed += $this->tenants->run($tenant, function (): int {
                $now = CarbonImmutable::now();
                foreach (ReportSchedule::query()->where('next_at', '<=', $now)->get() as $schedule) {
                    $schedule->update(['next_at' => $this->schedules->next($schedule, $now)]);
                }
                $count = ReportDelivery::query()->where('status', 'queued')->update(['status' => 'failed']);
                if ($count > 0) {
                    $this->audit->record('controlling.deliveries_failed_by_restore', null, ['count' => $count]);
                }

                return $count;
            });
        }

        return $failed;
    }
}
