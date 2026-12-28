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
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Traits\Localizable;
use Modules\EinvoiceInbound\Domain\Mailboxes;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/**
 * Read new e-invoices from the mailbox of every company that has one (PRD-INV-14).
 * Each company in a process of its own: whatever a file or a mail server of one
 * breaks, the others are read.
 */
class FetchInvoices extends Command
{
    use Localizable;

    /** Processes per company and run. */
    private const int TRIES = 10;

    /** After them the rest of the mails of a company waits for the next run. */
    private const int SECONDS = 300;

    protected $signature = 'projektrack:einvoices:fetch {--tenant= : Only this company, in this process}';

    protected $description = 'Take in e-invoices from the mailboxes of the companies';

    public function handle(TenantContext $context): int
    {
        $only = $this->option('tenant');
        if (is_string($only)) {
            $tenant = Tenant::query()->where('slug', $only)->firstOrFail();
            $count = $context->run($tenant, fn (): int => $this->withLocale($tenant->default_locale, fn (): int => $this->reads() ? app(Mailboxes::class)->check() : 0));
            $this->line("{$only}: {$count} invoice(s).");

            return self::SUCCESS;
        }
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            if ($context->run($tenant, fn (): bool => $this->reads() && app(Mailboxes::class)->current() !== null) !== true) {
                continue;
            }
            // Ends without a word when the memory is gone (255); the mail that did it is marked, so go on after it.
            for ($i = 0, $code = 255, $until = microtime(true) + self::SECONDS; $i < self::TRIES && microtime(true) < $until && ! in_array($code, [0, 1], true); $i++) {
                try {
                    // On the command line PHP often has no limit of memory: one PDF could take all the server has.
                    $result = Process::path(base_path())->timeout(600)->run([PHP_BINARY, '-d', 'memory_limit=256M', 'artisan', 'projektrack:einvoices:fetch', "--tenant={$tenant->slug}"]);
                } catch (ProcessTimedOutException) {
                    // The rest of its mails wait for the next check, those of the others do not.
                    break;
                } catch (ProcessSignaledException) {
                    // Ended by the system, for example without memory: like 255.
                    continue;
                }
                $code = $result->exitCode();
            }
            $this->line($code === 0 ? trim($result->output()) : "{$tenant->slug}: failed.");
        }

        return self::SUCCESS;
    }

    /** Without a license nothing new is taken in, as on the screen. */
    private function reads(): bool
    {
        return app(TenantModules::class)->isEnabled('einvoice_inbound') && app(EditionGate::class)->allows(Edition::Business);
    }
}
