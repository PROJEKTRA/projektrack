<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning;

use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\User;
use App\Privacy\ContactRecords;
use App\Settings\CompanyBasics;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientEvents;
use Modules\Dunning\Domain\ContactReminders;
use Modules\Dunning\Domain\Dunning;
use Modules\Dunning\Domain\DunningLevel;
use Modules\Dunning\Domain\QueuedNotices;
use Modules\Dunning\Domain\ReminderEvents;

/**
 * Reminders for overdue invoices (PRD-INV-17, Business edition).
 */
class DunningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QueuedNotices::class], QueuedMails::TAG);
        $this->app->tag([ReminderEvents::class], ClientEvents::TAG);
        $this->app->tag([ContactReminders::class], ContactRecords::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('invoices', ['dunning_levels', 'dunning_notices', 'dunning_deliveries', 'dunning_holds']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'dunning');
        // S-1787: fees are kept without a currency of their own, so the currency stays.
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => DunningLevel::query()->where('fee_minor', '>', 0)->exists());
        $this->app->make(Dashboard::class)->add('dunning', fn (User $user): array => $user->can('dunning.run')
            ? [['label' => 'dunning:dashboard.ready', 'value' => (string) count(array_filter($this->app->make(Dunning::class)->overview(), fn (array $row): bool => $row['ready'])), 'href' => route('dunning.index', absolute: false)]]
            : []);
    }
}
