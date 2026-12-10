<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning;

use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\Models\User;
use Illuminate\Support\ServiceProvider;
use Modules\Dunning\Domain\Dunning;
use Modules\Dunning\Domain\QueuedNotices;

/**
 * Reminders for overdue invoices (PRD-INV-17, Business edition).
 */
class DunningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QueuedNotices::class], QueuedMails::TAG);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'dunning');
        $this->app->make(Dashboard::class)->add('dunning', fn (User $user): array => $user->can('dunning.run')
            ? [['label' => 'dunning:dashboard.ready', 'value' => (string) count(array_filter($this->app->make(Dunning::class)->overview(), fn (array $row): bool => $row['ready'])), 'href' => route('dunning.index', absolute: false)]]
            : []);
    }
}
