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
use Modules\Invoices\Domain\InvoiceMails;
use Throwable;

/**
 * Deletes words and extra files of mailed invoices after the time the company chose (S-1845).
 */
class ClearMails extends Command
{
    protected $signature = 'projektrack:invoices:clear-mails';

    protected $description = 'Delete the texts and extra files of mailed invoices after the time each company chose';

    public function handle(TenantContext $context): int
    {
        $result = self::SUCCESS;
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            try {
                $context->run($tenant, function (): void {
                    if (app(TenantModules::class)->isEnabled('invoices')) {
                        app(InvoiceMails::class)->clear();
                    }
                });
            } catch (Throwable $e) {
                // One company never holds up the others.
                report($e);
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
