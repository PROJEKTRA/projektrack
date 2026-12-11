<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices;

use App\Automation\Automations;
use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\Doctor\FindingSource;
use App\Models\User;
use App\Search\Search;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Invoices\Console\CheckNumbers;
use Modules\Invoices\Console\DemoData;
use Modules\Invoices\Console\DraftRecurring;
use Modules\Invoices\Console\RaiseOverdue;
use Modules\Invoices\Console\VerifyArchive;
use Modules\Invoices\Contracts\BillableExpenses;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Modules\Invoices\Contracts\OpenInvoices;
use Modules\Invoices\Domain\Basis;
use Modules\Invoices\Domain\BilledTime;
use Modules\Invoices\Domain\Drafts;
use Modules\Invoices\Domain\ExpenseInvoices;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceAutomation;
use Modules\Invoices\Domain\MonthlyRevenue;
use Modules\Invoices\Domain\NoExpenses;
use Modules\Invoices\Domain\NumberFindings;
use Modules\Invoices\Domain\QueuedDeliveries;
use Modules\Invoices\Domain\Receivables;
use Modules\Invoices\Domain\ReportLinks;
use Modules\Invoices\Domain\Seller;
use Modules\Projects\Contracts\BilledWork;
use Modules\ServiceReports\Contracts\ReportInvoices;

/**
 * Invoices: draft, finalize, cancel, payments (S-0961 to S-0966).
 */
class InvoicesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceDrafts::class, Drafts::class);
        $this->app->bind(DocumentBasis::class, Basis::class);
        $this->app->bind(OpenInvoices::class, Receivables::class);
        $this->app->bind(ReportInvoices::class, ReportLinks::class);
        $this->app->bind(BilledWork::class, BilledTime::class);
        $this->app->bind(BilledExpenses::class, ExpenseInvoices::class);
        // Expenses rebind this (S-0999).
        $this->app->bindIf(BillableExpenses::class, NoExpenses::class);
        $this->app->tag([NumberFindings::class], FindingSource::TAG);
        $this->app->tag([QueuedDeliveries::class], QueuedMails::TAG);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Automations::class)->add('invoices', InvoiceAutomation::class);
        // Seller data first: without them no invoice can be issued (BL-071).
        $this->app->make(Dashboard::class)->step('invoices', 'invoices:dashboard.seller_step', fn (): string => route('admin.settings.index', absolute: false), fn (): bool => $this->app->make(Seller::class)->complete());
        $this->app->make(Dashboard::class)->step('invoices', 'invoices:dashboard.step', fn (): string => route('invoices.index', absolute: false), fn (): bool => Invoice::query()->where('status', 'finalized')->exists());
        $this->app->make(Dashboard::class)->add('invoices', function (User $user): array {
            if (! $user->can('invoices.view')) {
                return [];
            }
            $open = fn () => Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->whereRaw('paid_minor < gross_minor + credited_minor');
            $overdue = $open()->whereDate('due_date', '<', now($this->app->make(TenantContext::class)->current()->timezone)->toDateString())->count();

            return [
                ['label' => 'invoices:dashboard.open', 'value' => (string) $open()->count(), 'href' => route('invoices.index', ['show' => 'open'], absolute: false)],
                ['label' => 'invoices:dashboard.overdue', 'value' => (string) $overdue, 'href' => route('invoices.index', ['show' => 'open'], absolute: false), 'alert' => $overdue > 0],
            ];
        });
        // Issued ones: a draft has no number yet.
        $this->app->make(Search::class)->add('invoices', function (User $user, string $words): array {
            if (! $user->can('invoices.view')) {
                return [];
            }
            $found = Invoice::query()->whereRaw("lower(number) like ? escape '!'", [Search::like($words)])->orderByDesc('issue_date')->orderByDesc('number')->limit(Search::MOST)->get();
            $names = $this->app->make(CompanyDirectory::class)->names(array_values(array_unique($found->map(fn (Invoice $i): string => $i->company_id)->all())));

            return array_values($found->map(fn (Invoice $i): array => ['id' => $i->id, 'title' => (string) $i->number, 'hint' => $names[$i->company_id] ?? '', 'href' => route('invoices.show', $i->id, false)])->all());
        });
        $this->app->make(Dashboard::class)->chart('invoices', function (User $user): ?array {
            if (! $user->can('invoices.view')) {
                return null;
            }
            $tenant = $this->app->make(TenantContext::class)->current();
            $months = $this->app->make(MonthlyRevenue::class)->last(now($tenant->timezone)->toDateString(), $tenant->base_currency);

            return [
                'key' => 'invoices.months',
                'title' => 'invoices:dashboard.chart',
                'unit' => 'money',
                'currency' => $tenant->base_currency,
                'href' => route('invoices.index', absolute: false),
                'labels' => $months['labels'],
                'series' => [['label' => 'invoices:dashboard.net', 'values' => $months['values']]],
            ];
        });
        $this->commands([DemoData::class, VerifyArchive::class, CheckNumbers::class, DraftRecurring::class, RaiseOverdue::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(RaiseOverdue::class)->dailyAt('06:20')->withoutOverlapping(30));
        // Nightly, so a gap or a changed document is found the next morning (BL-031).
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(CheckNumbers::class)->dailyAt('03:45')->withoutOverlapping(30));
        // Hourly: a company in any time zone has its drafts in the morning, and a missed run is made up for.
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(DraftRecurring::class)->hourlyAt(10)->withoutOverlapping(30));
        $this->loadViewsFrom(__DIR__.'/resources/views', 'invoices');
    }
}
