<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm;

use App\Assistant\Actions;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactRecords;
use App\Samples\Samples;
use App\Samples\SampleSource;
use App\Search\SearchSource;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientLooks;
use Modules\Crm\Contracts\ClientPanel;
use Modules\Crm\Contracts\ClientRates;
use Modules\Crm\Contracts\ClientRoundings;
use Modules\Crm\Contracts\ClientTax;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\Crm\Contracts\SampleCustomer;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\ContactPeople;
use Modules\Crm\Domain\Contacts;
use Modules\Crm\Domain\Directory;
use Modules\Crm\Domain\NoClientLooks;
use Modules\Crm\Domain\NoClientPanel;
use Modules\Crm\Domain\NoClientRates;
use Modules\Crm\Domain\NoClientRoundings;
use Modules\Crm\Domain\NoClientTax;
use Modules\Crm\Domain\ProspectNotice;
use Modules\Crm\Domain\Prospects;
use Modules\Crm\Domain\SampleClients;
use Modules\Crm\Http\ChangeCompany;
use Modules\Crm\Http\CompanySearchSource;
use Modules\Crm\Http\ContactSearchSource;
use Modules\Crm\Http\CreateCompany;

/**
 * Customers and contacts (S-0939).
 */
class CrmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CompanyDirectory::class, Directory::class);
        $this->app->bind(ContactDirectory::class, Contacts::class);
        $this->app->bindIf(ClientPanel::class, NoClientPanel::class);
        $this->app->bindIf(ClientRates::class, NoClientRates::class);
        $this->app->bindIf(ClientRoundings::class, NoClientRoundings::class);
        $this->app->bindIf(ClientLooks::class, NoClientLooks::class);
        $this->app->bindIf(ClientTax::class, NoClientTax::class);
        // Customers in the global search (PRD-CORE-08).
        $this->app->tag([CompanySearchSource::class, ContactSearchSource::class], SearchSource::TAG);
        $this->app->tag([ContactPeople::class], ContactRecords::TAG);
        $this->app->bind(SampleCustomer::class, SampleClients::class);
        $this->app->tag([SampleClients::class], SampleSource::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('customers', ['companies', 'company_tax_profiles', 'company_sites', 'addresses', 'contacts', 'tax_exemption_certificates', 'vat_id_validations']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(CreateCompany::class, ChangeCompany::class);
        Artisan::command('projektrack:crm:prospects', function (): int {
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    $erased = app(TenantContext::class)->run($tenant, function (): ?int {
                        // Settings and pages of a switched-off module are gone, so it rests.
                        if (! app(TenantModules::class)->isEnabled('crm')) {
                            return null;
                        }
                        $prospects = app(Prospects::class);
                        $result = $prospects->due();
                        // Who may change customers may also keep one.
                        $people = $result['notified'] === [] ? [] : User::query()->whereNull('deactivated_at')->get()->filter(fn (User $u): bool => $u->can('crm.manage'))->all();
                        foreach ($result['notified'] as $company) {
                            $reached = false;
                            $notice = new ProspectNotice($company->id, $company->number, (string) $prospects->erasedOn($company)?->toDateString());
                            foreach ($people as $person) {
                                try {
                                    $person->notify($notice);
                                    $reached = true;
                                } catch (\Throwable $e) {
                                    report($e);
                                }
                            }
                            // Nothing is erased that nobody was told about.
                            if (! $reached) {
                                $company->forceFill(['prospect_notified_on' => null])->save();
                            }
                        }

                        return $result['erased'];
                    });
                    Log::info('Unused prospects erased', ['tenant_id' => $tenant->id, 'count' => $erased]);
                } catch (\Throwable $e) {
                    // One company does not hold up the others.
                    report($e);
                }
            }

            return 0;
        })->purpose('Tell about prospects whose data ends soon and erase it when the time is over');
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('projektrack:crm:prospects')->dailyAt('04:20')->withoutOverlapping(30));
        $this->app->make(Dashboard::class)->step('crm', 'crm:dashboard.step', fn (): string => route('crm.companies.index', absolute: false), fn (): bool => Samples::without(Company::query())->exists());
    }
}
