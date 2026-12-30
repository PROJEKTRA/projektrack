<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices;

use App\Assistant\Actions;
use App\Automation\Automations;
use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Doctor\FindingSource;
use App\Documents\NumberSequence;
use App\I18n\Formats;
use App\Models\User;
use App\Privacy\ContactRecords;
use App\SavedViews\ListSource;
use App\Search\SearchSource;
use App\SecondLook\SecondLooks;
use App\Settings\CompanyBasics;
use App\Settings\CountryChanging;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Tenancy\TenantContext;
use App\Update\Kept;
use App\Update\WorkSince;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientEvents;
use Modules\Crm\Contracts\ClientLooks;
use Modules\Crm\Contracts\ClientTax;
use Modules\Crm\Contracts\ProspectHold;
use Modules\Expenses\Contracts\BilledExpenses;
use Modules\Invoices\Console\CheckNumbers;
use Modules\Invoices\Console\ClearMails;
use Modules\Invoices\Console\DemoData;
use Modules\Invoices\Console\DraftRecurring;
use Modules\Invoices\Console\RaiseOverdue;
use Modules\Invoices\Console\VerifyArchive;
use Modules\Invoices\Contracts\BillableExpenses;
use Modules\Invoices\Contracts\BillableQuotes;
use Modules\Invoices\Contracts\CatalogItems;
use Modules\Invoices\Contracts\DeliveryStock;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Contracts\InvoiceDrafts;
use Modules\Invoices\Contracts\InvoicePayments;
use Modules\Invoices\Contracts\OpenInvoices;
use Modules\Invoices\Contracts\SavedTexts;
use Modules\Invoices\Domain\BankPayments;
use Modules\Invoices\Domain\Basis;
use Modules\Invoices\Domain\BilledTime;
use Modules\Invoices\Domain\CatalogReader;
use Modules\Invoices\Domain\CheckCountry;
use Modules\Invoices\Domain\CheckMailMonths;
use Modules\Invoices\Domain\CheckNumbering;
use Modules\Invoices\Domain\CheckSellerData;
use Modules\Invoices\Domain\ClientTaxCase;
use Modules\Invoices\Domain\ContactInvoices;
use Modules\Invoices\Domain\ContractPlans;
use Modules\Invoices\Domain\DocumentLooks;
use Modules\Invoices\Domain\Drafts;
use Modules\Invoices\Domain\ExpenseInvoices;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceAutomation;
use Modules\Invoices\Domain\InvoiceEvents;
use Modules\Invoices\Domain\KeepLayoutVersion;
use Modules\Invoices\Domain\KeepVatStatus;
use Modules\Invoices\Domain\KeptInvoices;
use Modules\Invoices\Domain\MonthlyRevenue;
use Modules\Invoices\Domain\NoExpenses;
use Modules\Invoices\Domain\NoQuotes;
use Modules\Invoices\Domain\NumberFindings;
use Modules\Invoices\Domain\OfficialCheckFindings;
use Modules\Invoices\Domain\ProspectInvoices;
use Modules\Invoices\Domain\QueuedDeliveries;
use Modules\Invoices\Domain\Receivables;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Invoices\Domain\ReportLinks;
use Modules\Invoices\Domain\SavedTextReader;
use Modules\Invoices\Domain\Seller;
use Modules\Invoices\Domain\Stock;
use Modules\Invoices\Domain\VatStatus;
use Modules\Invoices\Http\DraftInvoice;
use Modules\Invoices\Http\InvoiceSearchSource;
use Modules\Invoices\Http\InvoiceTime;
use Modules\Invoices\Http\InvoiceViews;
use Modules\Invoices\Http\SetUpSeller;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\ContractBilling;
use Modules\Rates\Contracts\CurrencyRates;
use Modules\ServiceReports\Contracts\ReportInvoices;

/**
 * Invoices: draft, finalize, cancel, payments (S-0961 to S-0966).
 */
class InvoicesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceDrafts::class, Drafts::class);
        // Keeps the changes for one request.
        $this->app->scoped(VatStatus::class);
        $this->app->bind(DocumentBasis::class, Basis::class);
        // The look on the page of a client (S-1853).
        $this->app->bind(ClientLooks::class, DocumentLooks::class);
        $this->app->bind(ClientTax::class, ClientTaxCase::class);
        $this->app->bind(SavedTexts::class, SavedTextReader::class);
        $this->app->bind(CatalogItems::class, CatalogReader::class);
        $this->app->bind(DeliveryStock::class, Stock::class);
        $this->app->bind(ContractBilling::class, ContractPlans::class);
        $this->app->bind(OpenInvoices::class, Receivables::class);
        $this->app->bind(InvoicePayments::class, BankPayments::class);
        $this->app->bind(ReportInvoices::class, ReportLinks::class);
        $this->app->bind(BilledWork::class, BilledTime::class);
        $this->app->bind(BilledExpenses::class, ExpenseInvoices::class);
        // Expenses rebind this (S-0999).
        $this->app->bindIf(BillableExpenses::class, NoExpenses::class);
        // Quotes rebind this (S-1718).
        $this->app->bindIf(BillableQuotes::class, NoQuotes::class);
        $this->app->tag([NumberFindings::class, OfficialCheckFindings::class], FindingSource::TAG);
        $this->app->tag([InvoiceSearchSource::class], SearchSource::TAG);
        $this->app->tag([InvoiceEvents::class], ClientEvents::TAG);
        // The list under a name (S-1808, S-1809).
        $this->app->tag([InvoiceViews::class], ListSource::TAG);
        $this->app->tag([ProspectInvoices::class], ProspectHold::TAG);
        $this->app->tag([KeptInvoices::class], Kept::TAG);
        $this->app->bind('invoices.numbered', fn (): array => ['invoices']);
        $this->app->tag(['invoices.numbered'], WorkSince::NUMBERED);
        $this->app->tag([QueuedDeliveries::class], QueuedMails::TAG);
        $this->app->tag([ContactInvoices::class], ContactRecords::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('invoices', ['invoices', 'invoice_lines', 'invoice_times', 'invoice_payments', 'invoice_deliveries', 'invoice_originals', 'invoice_expenses', 'recurring_invoices', 'sales_tax_rates', 'invoice_designs', 'invoice_design_versions', 'document_looks', 'customer_looks', 'invoice_text_blocks', 'invoice_catalog_items', 'invoice_stock_movements'], ['customers', 'projects'], fn (): int => Invoice::query()->where('status', '!=', 'draft')->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(InvoiceTime::class, DraftInvoice::class, SetUpSeller::class);
        Event::listen(SettingsSaving::class, CheckNumbering::class);
        Event::listen(SettingsSaving::class, CheckSellerData::class);
        Event::listen(SettingsSaving::class, CheckMailMonths::class);
        // After the checks: nothing is kept of a refused save.
        Event::listen(SettingsSaving::class, KeepLayoutVersion::class);
        $this->app->make(Automations::class)->add('invoices', InvoiceAutomation::class);
        // S-1787: the first questions of the company, and what was built on their answers.
        $basics = $this->app->make(CompanyBasics::class);
        $basics->ask('invoices', 'vat_status', function (): ?string {
            $latest = $this->app->make(VatStatus::class)->latest();

            return $latest === null ? null : (string) __('invoices:basics.vat_status_until', ['date' => $this->app->make(Formats::class)->current()->day($latest['from']), 'status' => __("invoices:settings.{$latest['before']}")]);
        });
        $basics->lock('currency', fn (): bool => Invoice::query()->exists() || RecurringInvoice::query()->exists());
        $basics->lock('country', fn (): bool => Invoice::query()->whereNotNull('number')->exists());
        Event::listen(CountryChanging::class, CheckCountry::class);
        // The last to hear of new settings: it writes down the day.
        Event::listen(SettingsSaving::class, KeepVatStatus::class);
        // Seller data first: without them no invoice can be issued (BL-071).
        $this->app->make(Dashboard::class)->step('invoices', 'invoices:dashboard.seller_step', fn (): string => route('admin.settings.index', absolute: false), fn (): bool => $this->app->make(Seller::class)->complete());
        $this->app->make(Dashboard::class)->step('invoices', 'invoices:dashboard.step', fn (): string => route('invoices.index', absolute: false), fn (): bool => Invoice::query()->where('status', 'finalized')->exists());
        $this->app->make(Dashboard::class)->step('invoices', 'invoices:dashboard.numbering_step', fn (): string => route('admin.settings.index', absolute: false), fn (): bool => NumberSequence::query()->where('document_type', 'invoice')->exists() || $this->app->make(Settings::class)->get('invoices.number_prefix') !== null || $this->app->make(Settings::class)->get('invoices.number_start') !== null);
        $this->app->make(Dashboard::class)->step('invoices', 'invoices:dashboard.legal_step', fn (): string => route('admin.settings.index', absolute: false), fn (): bool => $this->app->make(Seller::class)->textsConfirmed());
        // One click to the dialog of a new invoice (S-1742).
        $this->app->make(Dashboard::class)->action('invoices', fn (User $user): array => $user->can('invoices.create')
            ? [['label' => 'invoices:dashboard.write', 'href' => route('invoices.index', ['new' => 1], absolute: false), 'icon' => 'invoice']]
            : [], 10);
        $this->app->make(Dashboard::class)->add('invoices', function (User $user): array {
            if (! $user->can('invoices.view')) {
                return [];
            }
            $open = fn () => Invoice::query()->where('kind', 'invoice')->where('status', 'finalized')->whereRaw('paid_minor < gross_minor + credited_minor');
            $today = now($this->app->make(TenantContext::class)->current()->timezone)->toDateString();
            $late = fn () => $open()->whereDate('due_date', '<', $today);
            $overdue = $late()->count();
            // What is still to come in, per currency and never added across them (S-1742).
            $format = $this->app->make(Formats::class)->for($user);
            $sum = fn (Builder $q): string => $q->toBase()->selectRaw('currency, sum(gross_minor + credited_minor - paid_minor) as total')->groupBy('currency')->orderBy('currency')->get()
                ->map(function (object $row) use ($format): string {
                    /** @var object{currency: string, total: int|numeric-string} $row */
                    return $format->money((int) $row->total, $row->currency);
                })->implode(' · ');

            return [
                ['label' => 'invoices:dashboard.open', 'value' => (string) $open()->count(), 'detail' => $sum($open()), 'href' => route('invoices.index', ['show' => 'open'], absolute: false)],
                ['label' => 'invoices:dashboard.overdue', 'value' => (string) $overdue, 'detail' => $sum($late()), 'href' => route('invoices.index', ['show' => 'open'], absolute: false), 'alert' => $overdue > 0],
            ];
        });
        $this->app->make(Dashboard::class)->add('invoices', fn (User $user): array => $this->app->make(SecondLooks::class)->card('invoices', 'invoices', $user));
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
        // Income of the result of the period (S-1742): every issued document by its issue date, net and
        // signed, so credit notes and cancellations take off in the month they were issued.
        $this->app->make(Dashboard::class)->figures('invoices', 'income', function (User $user, string $first, string $last, string $currency): ?array {
            if (! $user->can('invoices.view')) {
                return null;
            }
            $issued = fn () => Invoice::query()->where('status', '!=', 'draft')->whereDate('issue_date', '>=', $first)->whereDate('issue_date', '<=', $last);

            // In euros with the counter value in KM sealed in it: that rate is fixed by law, so it is the one on
            // the document (S-1833). Quotation marks in texts of people are escaped there and never match.
            $rate = $this->app->make(CurrencyRates::class)->quote('EUR', $currency, $last)['rate'] ?? null;
            $converted = $currency === 'BAM' && $rate !== null ? $issued()->where('currency', 'EUR')->where('snapshot', 'like', '%"counter":{"currency":"BAM"%')->get(['id', 'issue_date', 'net_minor']) : new Collection;

            return [
                'amounts' => [
                    ...$issued()->where('currency', $currency)->get(['issue_date', 'net_minor'])->map(fn (Invoice $i): array => [(string) $i->issue_date?->format('Y-m'), $i->net_minor])->all(),
                    ...$converted->map(fn (Invoice $i): array => [(string) $i->issue_date?->format('Y-m'), BigRational::of($i->net_minor)->multipliedBy($rate ?? 0)->toScale(0, RoundingMode::HalfUp)->toInt()])->all(),
                ],
                'other' => $issued()->where('currency', '!=', $currency)->count() > $converted->count(),
                'converted' => $converted->isNotEmpty(),
                'link' => $user->can('invoices.create') ? ['label' => 'invoices:dashboard.write', 'href' => route('invoices.index', ['new' => 1], absolute: false)] : null,
            ];
        });
        $this->commands([DemoData::class, VerifyArchive::class, CheckNumbers::class, DraftRecurring::class, RaiseOverdue::class, ClearMails::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(ClearMails::class)->dailyAt('04:55')->withoutOverlapping(60));
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(RaiseOverdue::class)->dailyAt('06:20')->withoutOverlapping(30));
        // Nightly, so a gap or a changed document is found the next morning (BL-031).
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(CheckNumbers::class)->dailyAt('03:45')->withoutOverlapping(30));
        // Hourly: a company in any time zone has its drafts in the morning, and a missed run is made up for.
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command(DraftRecurring::class)->hourlyAt(10)->withoutOverlapping(30));
        $this->loadViewsFrom(__DIR__.'/resources/views', 'invoices');
    }
}
