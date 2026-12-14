<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound;

use App\Dashboard\Dashboard;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ProspectHold;
use Modules\EinvoiceInbound\Console\FetchInvoices;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\ProjectPurchases;
use Modules\EinvoiceInbound\Domain\ProspectPurchases;
use Modules\Projects\Contracts\PurchasedCosts;

/**
 * Invoices of suppliers as e-invoices (PRD-INV-14, Business edition).
 */
class EinvoiceInboundServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Costs of suppliers in project controlling.
        $this->app->bind(PurchasedCosts::class, ProjectPurchases::class);
        $this->app->tag([ProspectPurchases::class], ProspectHold::TAG);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->commands([FetchInvoices::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(FetchInvoices::class)->everyFifteenMinutes()->withoutOverlapping(30));
        $this->app->make(Dashboard::class)->add('einvoice_inbound', fn (User $user): array => $user->can('einvoice_inbound.assign')
            ? [['label' => 'einvoice_inbound:dashboard.received', 'value' => (string) IncomingInvoice::query()->where('status', 'received')->count(), 'href' => route('einvoice_inbound.index', absolute: false)]]
            : []);
    }
}
