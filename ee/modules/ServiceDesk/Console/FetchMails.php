<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Console;

use App\Licensing\EditionGate;
use App\Models\Tenant;
use App\Modules\Edition;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Traits\Localizable;
use Modules\EinvoiceInbound\Contracts\OwnProcess;
use Modules\ServiceDesk\Domain\IncomingMails;
use Modules\ServiceDesk\Domain\MailIntake;
use Modules\ServiceDesk\Domain\ServiceMailbox;

/** Reads the mailboxes for requests of every company that has one (S-1976), each in a process of its own. */
class FetchMails extends Command
{
    use Localizable;

    /** After them the rest of the mails of a company waits for the next run. */
    private const int SECONDS = 120;

    protected $signature = 'projektrack:service-desk:mails {--tenant= : Only this company, in this process}';

    protected $description = 'Take in requests from the mailboxes of the companies';

    public function handle(TenantContext $context): int
    {
        $only = $this->option('tenant');
        if (is_string($only)) {
            $tenant = Tenant::query()->where('slug', $only)->firstOrFail();
            $count = $context->run($tenant, fn (): int => $this->withLocale($tenant->default_locale, fn (): int => $this->reads() ? app(MailIntake::class)->check() : 0));
            $this->line("{$only}: {$count} mail(s).");

            return self::SUCCESS;
        }
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            if ($context->run($tenant, fn (): bool => $this->reads() && ServiceMailbox::query()->exists()) === true) {
                $this->line(OwnProcess::run('projektrack:service-desk:mails', $tenant, self::SECONDS) ?? "{$tenant->slug}: failed.");
            } else {
                // Without a mailbox, or while nothing is read, mails that wait still go after their time.
                $context->run($tenant, fn () => app(IncomingMails::class)->clean());
            }
        }

        return self::SUCCESS;
    }

    /** Without a license nothing new is taken in, as on the screen. */
    private function reads(): bool
    {
        return app(TenantModules::class)->isEnabled('servicedesk') && app(EditionGate::class)->allows(Edition::Business);
    }
}
