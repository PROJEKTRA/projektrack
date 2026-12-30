<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling;

use Illuminate\Support\ServiceProvider;
use Modules\Controlling\Domain\CompletionOfProjects;
use Modules\Projects\Contracts\CompletionCost;

/** Forecasts and other figures for steering projects (S-1918), Business edition. It counts from the figures of the core and keeps none itself. */
class ControllingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CompletionCost::class, CompletionOfProjects::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
