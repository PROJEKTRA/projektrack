<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Console;

use App\Licensing\EditionGate;
use App\Models\Tenant;
use App\Modules\Edition;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Modules\EinvoiceInbound\Domain\Mailboxes;

/**
 * Read new e-invoices from the mailbox of every company that has one (PRD-INV-14).
 */
class FetchInvoices extends Command
{
    protected $signature = 'projektrack:einvoices:fetch';

    protected $description = 'Take in e-invoices from the mailboxes of the companies';

    public function handle(TenantContext $context): int
    {
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            // Without a license nothing new is taken in, as on the screen.
            $count = $context->run($tenant, fn (): int => app(TenantModules::class)->isEnabled('einvoice_inbound') && app(EditionGate::class)->allows(Edition::Business) ? app(Mailboxes::class)->check() : 0);
            $this->line("{$tenant->slug}: {$count} invoice(s).");
        }

        return self::SUCCESS;
    }
}
