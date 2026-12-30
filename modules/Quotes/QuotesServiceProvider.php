<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes;

use App\Assistant\Actions;
use App\Automation\Automations;
use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactRecords;
use App\SavedViews\ListSource;
use App\Search\SearchSource;
use App\SecondLook\SecondLooks;
use App\Settings\CompanyBasics;
use App\Settings\CountryChanging;
use App\Settings\SettingsSaving;
use App\SharedLinks\SharedLinkTargets;
use App\Tenancy\TenantContext;
use App\Update\WorkSince;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientEvents;
use Modules\Crm\Contracts\ProspectErased;
use Modules\Crm\Contracts\ProspectHold;
use Modules\Invoices\Contracts\BillableQuotes;
use Modules\Projects\Contracts\ProjectOrigin;
use Modules\Quotes\Contracts\ComingQuotes;
use Modules\Quotes\Contracts\DraftsQuotes;
use Modules\Quotes\Contracts\QuoteMaterial;
use Modules\Quotes\Domain\CheckCountry;
use Modules\Quotes\Domain\CheckNumbering;
use Modules\Quotes\Domain\ContactQuotes;
use Modules\Quotes\Domain\DeliveryNote;
use Modules\Quotes\Domain\EraseProspectQuotes;
use Modules\Quotes\Domain\OrderConfirmation;
use Modules\Quotes\Domain\PastQuotes;
use Modules\Quotes\Domain\ProspectQuotes;
use Modules\Quotes\Domain\QueuedQuotes;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteAutomation;
use Modules\Quotes\Domain\QuoteEvents;
use Modules\Quotes\Domain\QuoteLink;
use Modules\Quotes\Domain\QuoteOrigin;
use Modules\Quotes\Domain\QuoteRoleHistory;
use Modules\Quotes\Domain\Quotes;
use Modules\Quotes\Domain\QuoteSums;
use Modules\Quotes\Domain\QuoteVersion;
use Modules\Quotes\Domain\WaitingQuotes;
use Modules\Quotes\Http\DraftQuote;
use Modules\Quotes\Http\InvoiceQuote;
use Modules\Quotes\Http\QuoteSearchSource;
use Modules\Quotes\Http\QuoteViews;
use Modules\Rates\Contracts\JobRoleUse;

/**
 * Quotes with versions, costing and online acceptance (S-0995 to S-0997).
 */
class QuotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProjectOrigin::class, QuoteOrigin::class);
        $this->app->bind(QuoteMaterial::class, PastQuotes::class);
        $this->app->bind(DraftsQuotes::class, Quotes::class);
        $this->app->bind(ComingQuotes::class, QuoteSums::class);
        $this->app->bind(BillableQuotes::class, WaitingQuotes::class);
        $this->app->tag([QueuedQuotes::class], QueuedMails::TAG);
        $this->app->bind('quotes.numbered', fn (): array => ['quotes', 'order_confirmations', 'delivery_notes']);
        $this->app->tag(['quotes.numbered'], WorkSince::NUMBERED);
        $this->app->tag([QuoteSearchSource::class], SearchSource::TAG);
        $this->app->tag([QuoteEvents::class], ClientEvents::TAG);
        // The list under a name (S-1808, S-1809).
        $this->app->tag([QuoteViews::class], ListSource::TAG);
        $this->app->tag([ContactQuotes::class], ContactRecords::TAG);
        $this->app->tag([ProspectQuotes::class], ProspectHold::TAG);
        // Quote lines keep a work role from being deleted (S-1746).
        $this->app->tag([QuoteRoleHistory::class], JobRoleUse::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('sales', ['quotes', 'quote_versions', 'quote_lines', 'quote_files', 'quote_deliveries', 'order_confirmations', 'delivery_notes'], ['customers', 'projects'], fn (): int => OrderConfirmation::query()->count() + DeliveryNote::query()->count());
        Event::listen(ProspectErased::class, EraseProspectQuotes::class);
        Event::listen(SettingsSaving::class, CheckNumbering::class);
        Event::listen(CountryChanging::class, CheckCountry::class);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(DraftQuote::class, InvoiceQuote::class);
        $this->app->make(Automations::class)->add('quotes', QuoteAutomation::class);
        $this->loadViewsFrom(__DIR__.'/resources/views', 'quotes');
        Artisan::command('projektrack:quotes:reminders', function (): int {
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    app(TenantContext::class)->run($tenant, function (): void {
                        // A switched-off module rests.
                        if (app(TenantModules::class)->isEnabled('quotes')) {
                            app(Quotes::class)->remind();
                            app(QuoteAutomation::class)->ending();
                        }
                    });
                } catch (\Throwable $e) {
                    // One company that fails must not stop the others.
                    report($e);
                }
            }

            return 0;
        })->purpose('Tell about quotes that run out soon');
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('projektrack:quotes:reminders')->dailyAt('04:40')->withoutOverlapping(30));
        $this->callAfterResolving(SharedLinkTargets::class, fn (SharedLinkTargets $targets) => $targets->register($this->app->make(QuoteLink::class)));
        // S-1787: amounts of the company, so its currency stays.
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => Quote::query()->exists());
        // A quote that left the draft shows the taxes of the country.
        $this->app->make(CompanyBasics::class)->lock('country', fn (): bool => QuoteVersion::query()->where('status', '!=', 'draft')->exists());
        $this->app->make(Dashboard::class)->add('quotes', fn (User $user): array => $user->can('quotes.view') ? [[
            'label' => 'quotes:dashboard.open',
            'value' => (string) QuoteVersion::query()->where('status', 'sent')->whereDate('valid_until', '>=', $this->app->make(Quotes::class)->today())
                ->whereNotExists(fn (Builder $q) => $q->from('quote_versions as newer')->whereColumn('newer.quote_id', 'quote_versions.quote_id')->whereColumn('newer.version', '>', 'quote_versions.version')->where('newer.status', '!=', 'draft'))->count(),
            'href' => route('quotes.index', absolute: false),
        ]] : []);
        $this->app->make(Dashboard::class)->add('quotes', fn (User $user): array => $this->app->make(SecondLooks::class)->card('quotes', 'quotes', $user));
    }
}
