<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Audit\AuditLog;
use App\Backup\QueuedMails;
use App\Models\Tenant;
use App\Tenancy\TenantContext;

/** After a restore no question to a customer leaves again by itself. */
final readonly class QueuedQuestions implements QueuedMails
{
    public function __construct(private TenantContext $tenants, private AuditLog $audit) {}

    public function failAfterRestore(): int
    {
        $failed = 0;
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $failed += $this->tenants->run($tenant, function (): int {
                $count = Question::query()->where('mail_status', 'queued')->update(['mail_status' => 'failed']);
                if ($count > 0) {
                    $this->audit->record('automation_pro.questions_failed_by_restore', null, ['count' => $count]);
                }

                return $count;
            });
        }

        return $failed;
    }
}
