<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound;

use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Bank\Contracts\SupplierInvoices;
use Modules\Crm\Contracts\ProspectHold;
use Modules\EinvoiceInbound\Console\FetchInvoices;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\PaidInvoices;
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
        // Supplier invoices an outgoing payment of the bank may pay (S-1749).
        $this->app->bind(SupplierInvoices::class, PaidInvoices::class);
        $this->app->tag([ProspectPurchases::class], ProspectHold::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('invoices', ['incoming_invoices', 'incoming_invoice_allocations', 'incoming_invoice_payments', 'incoming_mailboxes', 'incoming_mails'], [], fn (): int => IncomingInvoice::query()->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->commands([FetchInvoices::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(FetchInvoices::class)->everyFifteenMinutes()->withoutOverlapping(30));
        // Supplier invoices in the expenses of the result of the period (S-1742): all not rejected, by issue
        // date, at what they cost the company; a credit note is negative.
        $this->app->make(Dashboard::class)->figures('einvoice_inbound', 'expense', function (User $user, string $first, string $last, string $currency): ?array {
            if (! $user->can('einvoice_inbound.view')) {
                return null;
            }
            // One cost once: the same invoice of a supplier received again counts only the first time,
            // and one addressed to another company not at all.
            /** @var array<array-key, list<IncomingInvoice>> $counted */
            $counted = [];
            $kept = IncomingInvoice::query()->where('status', '!=', 'rejected')->whereDate('issue_date', '>=', $first)->whereDate('issue_date', '<=', $last)
                ->orderBy('id')->get()
                ->reject(fn (IncomingInvoice $i): bool => in_array('buyer', (array) $i->problems, true))
                ->filter(function (IncomingInvoice $i) use (&$counted): bool {
                    if (array_any($counted[$i->number] ?? [], fn (IncomingInvoice $c): bool => $c->sameSupplier($i))) {
                        return false;
                    }
                    $counted[$i->number][] = $i;

                    return true;
                });

            return [
                'amounts' => array_values($kept->where('currency', $currency)->map(fn (IncomingInvoice $i): array => [$i->issue_date->format('Y-m'), $i->cost_minor])->all()),
                'other' => $kept->contains(fn (IncomingInvoice $i): bool => $i->currency !== $currency),
                'link' => null,
            ];
        });
        $this->app->make(Dashboard::class)->add('einvoice_inbound', fn (User $user): array => $user->can('einvoice_inbound.assign')
            ? [['label' => 'einvoice_inbound:dashboard.received', 'value' => (string) IncomingInvoice::query()->where('status', 'received')->count(), 'href' => route('einvoice_inbound.index', absolute: false)]]
            : []);
    }
}
