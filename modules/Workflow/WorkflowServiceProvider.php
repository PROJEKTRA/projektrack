<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow;

use App\DataReset\DataAreas;
use Illuminate\Support\ServiceProvider;
use Modules\Workflow\Contracts\WorkflowItems;
use Modules\Workflow\Contracts\Workflows;
use Modules\Workflow\Domain\Definitions;
use Modules\Workflow\Domain\NoItems;

/**
 * States and transitions shared by all modules (PRD-WF-01, ADR-0007).
 */
class WorkflowServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Definitions::class);
        $this->app->bind(Workflows::class, Definitions::class);
        // Modules with items that run on a workflow rebind this.
        $this->app->bindIf(WorkflowItems::class, NoItems::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('automation', ['workflow_definitions', 'workflow_versions']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
