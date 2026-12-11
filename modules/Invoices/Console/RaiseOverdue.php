<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Console;

use App\Models\Tenant;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Modules\Invoices\Domain\InvoiceAutomation;

/**
 * Tells automation rules which invoices are late since today (PRD-AUTO-01).
 */
class RaiseOverdue extends Command
{
    protected $signature = 'projektrack:invoices:overdue';

    protected $description = 'Start the automation rules for invoices that are overdue since today';

    public function handle(TenantContext $context): int
    {
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            $context->run($tenant, function (): void {
                if (app(TenantModules::class)->isEnabled('invoices')) {
                    app(InvoiceAutomation::class)->overdue();
                }
            });
        }

        return self::SUCCESS;
    }
}
