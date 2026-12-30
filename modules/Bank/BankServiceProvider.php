<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank;

use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Doctor\FindingSource;
use App\Installation\HashedByKey;
use App\Models\User;
use App\Settings\CompanyBasics;
use App\Update\WorkSince;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Bank\Console\CheckCash;
use Modules\Bank\Contracts\SupplierInvoices;
use Modules\Bank\Domain\BankHashes;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\CashEntry;
use Modules\Bank\Domain\CashFindings;
use Modules\Bank\Domain\CashMonth;
use Modules\Bank\Domain\NoSupplierInvoices;

/**
 * Bank accounts and statements (S-1727): what the bank reported, kept as it came.
 */
class BankServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Nobody keeps invoices of suppliers until a module says so (S-1749).
        $this->app->bindIf(SupplierInvoices::class, NoSupplierInvoices::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('bank', ['bank_accounts', 'bank_statements', 'bank_transactions', 'bank_matches', 'bank_rules', 'bank_payouts', 'bank_supplier_payouts', 'bank_receipts', 'cash_entries', 'cash_months'], ['invoices', 'expenses'], fn (): int => BankTransaction::query()->count() + CashEntry::query()->count() + CashMonth::query()->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'bank');
        // The cash book is checked every night, as the invoice numbers are (BL-167).
        $this->commands([CheckCash::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(CheckCash::class)->dailyAt('03:50')->withoutOverlapping(30));
        $this->app->tag([CashFindings::class], FindingSource::TAG);
        $this->app->bind('bank.numbered', fn (): array => ['cash_entries']);
        $this->app->tag(['bank.numbered'], WorkSince::NUMBERED);
        $this->app->tag([BankHashes::class], HashedByKey::TAG);
        // S-1787: amounts of the company, so its currency stays.
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => BankTransaction::query()->exists() || CashEntry::query()->exists() || CashMonth::query()->exists());
        $this->app->make(Dashboard::class)->action('bank', fn (User $user): array => $user->can('bank.match')
            ? [['label' => 'bank:dashboard.assign', 'href' => route('bank.index', absolute: false), 'icon' => 'bank']]
            : [], 30);
    }
}
