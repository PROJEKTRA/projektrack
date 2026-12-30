<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates;

use App\Assistant\Actions;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Settings\CompanyBasics;
use App\Users\UserLinks;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientRates;
use Modules\Projects\Contracts\ContractRates;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Contracts\PackageReferences;
use Modules\Projects\Contracts\WorkValues;
use Modules\Rates\Contracts\CurrencyRates;
use Modules\Rates\Contracts\CurrencySums;
use Modules\Rates\Contracts\ExpectedRates;
use Modules\Rates\Contracts\RoleRates;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\AgreedRates;
use Modules\Rates\Domain\ConvertedSums;
use Modules\Rates\Domain\EntryRate;
use Modules\Rates\Domain\EntryRatesByHand;
use Modules\Rates\Domain\ExchangeRates;
use Modules\Rates\Domain\PackageRules;
use Modules\Rates\Domain\PackageValues;
use Modules\Rates\Domain\PersonalRates;
use Modules\Rates\Domain\ProjectRoles;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\RatesInForce;
use Modules\Rates\Domain\StoredValues;
use Modules\Rates\Http\AddRate;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\RatesSetByHand;
use Modules\Timesheets\Contracts\TimeApproved;
use Modules\Timesheets\Contracts\TimeEntryDropped;

/**
 * Hourly rates and the value of approved time (S-0950).
 */
class RatesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalRates::class], PersonalRecords::TAG);
        $this->app->bind(TimeValues::class, StoredValues::class);
        $this->app->bind(ExpectedRates::class, Rates::class);
        $this->app->bind(RatesSetByHand::class, EntryRatesByHand::class);
        $this->app->bind(BookingRoles::class, ProjectRoles::class);
        $this->app->bind(JobRoleCatalog::class, ProjectRoles::class);
        $this->app->bind(ClientRates::class, RatesInForce::class);
        $this->app->bind(ContractRates::class, RatesInForce::class);
        $this->app->bind(WorkValues::class, PackageValues::class);
        $this->app->bind(CurrencyRates::class, ExchangeRates::class);
        $this->app->bind(CurrencySums::class, ConvertedSums::class);
        $this->app->bind(RoleRates::class, AgreedRates::class);
        $this->app->tag([PackageRules::class], PackageReferences::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('rates', ['rate_rules', 'exchange_rates', 'job_roles', 'user_job_roles', 'surcharge_rules', 'project_job_roles']);
        $this->app->make(DataAreas::class)->add('time', ['time_entry_valuations', 'entry_rates']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(AddRate::class);
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => RateRule::query()->exists() || EntryRate::query()->exists());
        $this->app->make(Dashboard::class)->step('rates', 'rates:dashboard.step', fn (): string => route('rates.index', absolute: false), fn (): bool => RateRule::query()->exists());
        // Right after an invitation: the person's hourly rate and job role (BL-071).
        $this->app->make(UserLinks::class)->add('rates', 'rates:users.link', fn (User $actor, User $person): ?string => $actor->can('rates.manage') && $actor->can('rates.view_sales') ? route('rates.index', ['user' => $person->id], absolute: false) : null);
        Event::listen(TimeApproved::class, fn (TimeApproved $event) => $this->app->make(Rates::class)->value($event));
        Event::listen(TimeEntryDropped::class, fn (TimeEntryDropped $event) => $this->app->make(Rates::class)->dropEntryRate($event));
    }
}
