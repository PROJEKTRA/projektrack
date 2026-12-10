<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff;

use App\Backup\QueuedMails;
use App\SharedLinks\SharedLinkTargets;
use Illuminate\Support\ServiceProvider;
use Modules\Signoff\Domain\QueuedRequests;
use Modules\Signoff\Domain\SignoffLink;

/**
 * Customers approve service reports through a link (PRD-REP-10, Business edition).
 */
class SignoffServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QueuedRequests::class], QueuedMails::TAG);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->callAfterResolving(SharedLinkTargets::class, fn (SharedLinkTargets $targets) => $targets->register($this->app->make(SignoffLink::class)));
    }
}
