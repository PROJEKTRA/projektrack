<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff;

use App\Backup\QueuedMails;
use App\DataReset\DataAreas;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\SharedLinks\SharedLinkTargets;
use Illuminate\Support\ServiceProvider;
use Modules\Signoff\Domain\ContactSignoffs;
use Modules\Signoff\Domain\PersonalSignoffs;
use Modules\Signoff\Domain\QueuedRequests;
use Modules\Signoff\Domain\SignoffLink;

/**
 * Customers approve service reports through a link (PRD-REP-10, Business edition).
 */
class SignoffServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalSignoffs::class], PersonalRecords::TAG);
        $this->app->tag([ContactSignoffs::class], ContactRecords::TAG);
        $this->app->tag([QueuedRequests::class], QueuedMails::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('reports', ['signoff_requests', 'signoff_events', 'signoff_deliveries']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->callAfterResolving(SharedLinkTargets::class, fn (SharedLinkTargets $targets) => $targets->register($this->app->make(SignoffLink::class)));
    }
}
