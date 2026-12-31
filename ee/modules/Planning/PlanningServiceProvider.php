<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning;

use App\DataReset\DataAreas;
use App\Modules\TenantModules;
use App\Privacy\PersonalRecords;
use App\Users\PersonDeleting;
use App\Users\PersonLeft;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Planning\Domain\OpenWork;
use Modules\Planning\Domain\PersonalPlans;

/** Planned hours of people on work packages, and capacity against plan (S-1925, S-1926), Business edition. */
class PlanningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalPlans::class], PersonalRecords::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('projects', ['planning_allocations', 'planning_days']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        Event::listen(PersonLeft::class, function (PersonLeft $event): void {
            if ($this->app->make(TenantModules::class)->isEnabled('planning')) {
                $this->app->make(OpenWork::class)->left($event->person);
            }
        });
        // Also where the module is switched off: the plan holds up nobody's deletion.
        Event::listen(PersonDeleting::class, fn (PersonDeleting $event) => $this->app->make(OpenWork::class)->deleted($event->person));
    }
}
