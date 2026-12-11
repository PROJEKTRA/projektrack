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
use Illuminate\Support\Traits\Localizable;
use Modules\Invoices\Domain\RecurringInvoices;

/**
 * A draft for every period of a recurring invoice that is due (PRD-INV-01).
 */
class DraftRecurring extends Command
{
    use Localizable;

    protected $signature = 'projektrack:invoices:recurring';

    protected $description = 'Make the invoice drafts of recurring invoices that are due';

    public function handle(TenantContext $context): int
    {
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            $count = $context->run($tenant, fn (): int => $this->withLocale($tenant->default_locale, fn (): int => app(TenantModules::class)->isEnabled('invoices') ? app(RecurringInvoices::class)->run() : 0));
            $this->line("{$tenant->slug}: {$count} draft(s).");
        }

        return self::SUCCESS;
    }
}
