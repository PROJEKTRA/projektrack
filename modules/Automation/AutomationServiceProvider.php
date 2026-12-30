<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation;

use App\Automation\Automations;
use App\Automation\Happened;
use App\Automation\Woken;
use App\Backup\QueuedMails;
use App\DataReset\DataAreas;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Automation\Domain\BasicSteps;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\PersonalRules;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\RulesInTemplate;
use Modules\Automation\Domain\Runs;
use Modules\Automation\Domain\RunsNamingContacts;
use Modules\Automation\Domain\WaitingRuns;
use Modules\Projects\Contracts\TemplateParts;

/**
 * Rules that act when something happens (PRD 5.14, ADR-0007).
 */
class AutomationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalRules::class], PersonalRecords::TAG);
        $this->app->tag([RunsNamingContacts::class], ContactRecords::TAG);
        $this->app->tag([WaitingRuns::class], QueuedMails::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('automation', ['automation_rules', 'automation_rule_versions', 'automation_runs', 'automation_heard']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $automations = $this->app->make(Automations::class);
        $automations->add('automation', BasicSteps::class);
        $automations->answerButtons(fn (string $module, string $itemId, string $projectId, User $user): array => $this->app->make(Rules::class)->buttons($module, $projectId, $user));
        $automations->answerRuns(fn (array $ids, User $user): array => $this->app->make(Runs::class)->links($ids, $user));
        $automations->servePaused(fn (): Engine => $this->app->make(Engine::class));
        Event::listen(Happened::class, function (Happened $happened): void {
            if ($this->app->make(TenantContext::class)->has() && $this->app->make(TenantModules::class)->isEnabled('automation')) {
                $this->app->make(Engine::class)->happened($happened);
            }
        });

        $this->app->make(TemplateParts::class)->add('automation', RulesInTemplate::class);
        Event::listen(Woken::class, function (Woken $woken): void {
            if ($this->app->make(TenantContext::class)->has() && $this->app->make(TenantModules::class)->isEnabled('automation')) {
                $this->app->make(Engine::class)->wake($woken->key);
            }
        });

        $everywhere = function (callable $do): void {
            foreach (Tenant::query()->get() as $tenant) {
                try {
                    $this->app->make(TenantContext::class)->run($tenant, function () use ($do): void {
                        if ($this->app->make(TenantModules::class)->isEnabled('automation')) {
                            $do($this->app->make(Engine::class));
                        }
                    });
                } catch (\Throwable $e) {
                    // One company does not hold up the others.
                    report($e);
                }
            }
        };
        Artisan::command('projektrack:automation:due', function () use ($everywhere): void {
            $everywhere(fn (Engine $engine) => $engine->due());
        })->purpose('Run the automation rules that are due and go on with those that waited');
        Artisan::command('projektrack:automation:prune', function () use ($everywhere): void {
            $everywhere(fn (Engine $engine) => $engine->prune());
        })->purpose('Delete old runs of automation rules');
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('projektrack:automation:due')->everyMinute()->withoutOverlapping(10);
            $schedule->command('projektrack:automation:prune')->dailyAt('04:10')->withoutOverlapping(30);
        });
    }
}
