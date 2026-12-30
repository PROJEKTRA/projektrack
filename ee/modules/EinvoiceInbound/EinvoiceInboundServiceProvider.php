<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound;

use App\Assistant\ExactReader;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\User;
use App\Settings\CompanyBasics;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Bank\Contracts\SupplierInvoices;
use Modules\Crm\Contracts\ProspectHold;
use Modules\EinvoiceInbound\Console\FetchInvoices;
use Modules\EinvoiceInbound\Contracts\ReadsMailbox;
use Modules\EinvoiceInbound\Domain\AssistantReader;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\IncomingInvoices;
use Modules\EinvoiceInbound\Domain\Mailboxes;
use Modules\EinvoiceInbound\Domain\PaidInvoices;
use Modules\EinvoiceInbound\Domain\ProjectPurchases;
use Modules\EinvoiceInbound\Domain\ProspectPurchases;
use Modules\EinvoiceInbound\Domain\SameBill;
use Modules\EinvoiceInbound\Domain\SameCosts;
use Modules\Expenses\Contracts\ReplacedExpenses;
use Modules\Invoices\Contracts\VatStatusChanged;
use Modules\Invoices\Contracts\VatStatusChanging;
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
        // Expenses that are the same cost as one of these invoices (S-1833).
        $this->app->bind(ReplacedExpenses::class, SameCosts::class);
        $this->app->tag([AssistantReader::class], ExactReader::TAG);
        $this->app->tag([Mailboxes::class], ReadsMailbox::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('invoices', ['incoming_invoices', 'incoming_invoice_allocations', 'incoming_invoice_payments', 'incoming_same_costs', 'incoming_mailboxes', 'incoming_mails'], [], fn (): int => IncomingInvoice::query()->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->commands([FetchInvoices::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(FetchInvoices::class)->everyFifteenMinutes()->withoutOverlapping(30));
        // S-1787: amounts of the company, so its currency stays.
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => IncomingInvoice::query()->exists());
        // The country decided which tax is part of the cost.
        $this->app->make(CompanyBasics::class)->lock('country', fn (): bool => IncomingInvoice::query()->exists());
        // Another VAT status: what is already booked on projects is named, then all costs follow the day of their service.
        Event::listen(VatStatusChanging::class, function (VatStatusChanging $change): void {
            array_push($change->affected, ...$this->app->make(IncomingInvoices::class)->recount($change->from, $change->status, null));
        });
        Event::listen(VatStatusChanged::class, function (VatStatusChanged $change): void {
            $this->app->make(IncomingInvoices::class)->recount($change->from, $change->status, $change->actor);
        });
        // Supplier invoices in the expenses of the result of the period (S-1742): all not rejected, by issue
        // date, at what they cost the company; a credit note is negative.
        $this->app->make(Dashboard::class)->figures('einvoice_inbound', 'expense', function (User $user, string $first, string $last, string $currency): ?array {
            if (! $user->can('einvoice_inbound.view')) {
                return null;
            }
            // One cost once: the same bill received or typed in again counts only the first time,
            // and one addressed to another company not at all.
            $kept = collect(SameBill::groups(IncomingInvoice::query()->where('status', '!=', 'rejected')->whereDate('issue_date', '>=', $first)->whereDate('issue_date', '<=', $last)
                ->orderBy('id')->get()))
                ->map(fn (array $copies): ?IncomingInvoice => array_find($copies, fn (IncomingInvoice $i): bool => ! in_array('buyer', (array) $i->problems, true)))->filter();

            return [
                'amounts' => array_values($kept->where('currency', $currency)->map(fn (IncomingInvoice $i): array => [$i->issue_date->format('Y-m'), $i->cost_minor])->all()),
                'other' => $kept->contains(fn (IncomingInvoice $i): bool => $i->currency !== $currency),
                'converted' => false,
                'link' => null,
            ];
        });
        $this->app->make(Dashboard::class)->add('einvoice_inbound', fn (User $user): array => $user->can('einvoice_inbound.assign')
            ? [['label' => 'einvoice_inbound:dashboard.received', 'value' => (string) IncomingInvoice::query()->where('status', 'received')->count(), 'href' => route('einvoice_inbound.index', absolute: false)]]
            : []);
    }
}
