<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Providers;

use App\Ai\Gateway;
use App\Ai\NoGateway;
use App\Ai\UseCases;
use App\Assistant\Actions;
use App\Automation\Automations;
use App\Automation\Causation;
use App\Dashboard\Dashboard;
use App\Figures\FigureList;
use App\Models\BrandProfile;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Modules\TenantModules;
use App\Settings\CompanyBasics;
use App\Users\InvitationChoices;
use App\Users\UserLinks;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Loads the module registry and registers each valid module's service provider
 * in dependency order. Per-tenant enable state is applied on top of this once
 * tenancy exists (S-0902); a module that is installed but disabled for a
 * tenant serves nothing to that tenant.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModuleRegistry::class, fn (): ModuleRegistry => new ModuleRegistry(
            [base_path('modules'), base_path('ee/modules')],
            $this->app->make(LoggerInterface::class),
            config('licensing.vendor_instance') === true,
        ));

        $this->app->singleton(FigureList::class);
        $this->app->singleton(Dashboard::class, function (): Dashboard {
            $dashboard = new Dashboard;
            $dashboard->step('core', 'core:dashboard.step.basics', fn (): string => route('setup.basics', absolute: false), fn (): bool => $this->app->make(CompanyBasics::class)->checked());
            $dashboard->step('core', 'core:dashboard.step.team', fn (): string => route('admin.users.index', absolute: false), fn (): bool => User::query()->count() > 1);
            $dashboard->step('core', 'core:dashboard.step.brand', fn (): string => route('admin.brand.edit', absolute: false), fn (): bool => BrandProfile::query()->exists());

            return $dashboard;
        });

        $this->app->singleton(UserLinks::class);
        $this->app->singleton(InvitationChoices::class);
        $this->app->singleton(CompanyBasics::class);
        $this->app->singleton(Automations::class);
        $this->app->singleton(UseCases::class);
        $this->app->singleton(Actions::class);
        // The AI module takes its place (ADR-0009).
        $this->app->bind(Gateway::class, NoGateway::class);
        $this->app->scoped(Causation::class);

        // Scoped: the per-tenant cache lives for one request or job only.
        $this->app->scoped(TenantModules::class);

        foreach ($this->app->make(ModuleRegistry::class)->all() as $module) {
            // By the name of the folder: the key "servicedesk" has its files in "ServiceDesk".
            $studly = basename($module->path);
            $provider = "Modules\\{$studly}\\{$studly}ServiceProvider";

            if (class_exists($provider)) {
                $this->app->register($provider);
            }
        }
    }
}
