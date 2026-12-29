<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product;

use App\DataReset\DataAreas;
use Illuminate\Support\ServiceProvider;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\ReleasesOfTasks;
use Modules\Work\Contracts\Releases;

/**
 * Products over several projects: goals, roadmap, releases, backlog and ideas (E19, Business edition).
 */
class ProductServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Access::class);
        // The module Work asks for the releases of a task (ADR-0014).
        $this->app->bind(Releases::class, ReleasesOfTasks::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('projects', ['products', 'product_projects', 'product_releases', 'product_events']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
