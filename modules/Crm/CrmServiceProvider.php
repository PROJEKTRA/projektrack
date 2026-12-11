<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm;

use App\Dashboard\Dashboard;
use App\Models\User;
use App\Search\Search;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Directory;
use Modules\Crm\Http\CompanySearch;

/**
 * Customers and contacts (S-0939).
 */
class CrmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CompanyDirectory::class, Directory::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Dashboard::class)->step('crm', 'crm:dashboard.step', fn (): string => route('crm.companies.index', absolute: false), fn (): bool => Company::query()->exists());
        $this->app->make(Search::class)->add('crm', fn (User $user, string $words): array => $user->can('crm.view')
            ? array_values(CompanySearch::query($words, 'active')->limit(Search::MOST)->get()->map(fn (Company $c): array => ['id' => $c->id, 'title' => $c->name, 'hint' => $c->number, 'href' => route('crm.companies.show', $c->id, false)])->all())
            : []);
    }
}
