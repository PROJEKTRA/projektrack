<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro;

use App\Ai\UseCase;
use App\Ai\UseCases;
use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\Tenant;
use App\Models\User;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Modules\AutomationPro\Domain\Accounts;
use Modules\AutomationPro\Domain\AiStep;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\Approvals;
use Modules\AutomationPro\Domain\ApprovalsNamingContacts;
use Modules\AutomationPro\Domain\PersonalVotes;
use Modules\AutomationPro\Domain\ProSteps;

/**
 * More for automation rules (PRD-AUTO-01 to PRD-AUTO-05, Business edition).
 */
class AutomationProServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->tag([PersonalVotes::class], PersonalRecords::TAG);
        $this->app->tag([ApprovalsNamingContacts::class], ContactRecords::TAG);
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('automation', ['automation_connections', 'automation_approvals', 'automation_approval_votes', 'automation_accounts']);
        $this->app->make(UseCases::class)->add(new UseCase(AiStep::USE, 'internal', ['rules']));
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Automations::class)->add('automation_pro', ProSteps::class);
        $this->app->make(Automations::class)->serveAccounts(fn (): Accounts => $this->app->make(Accounts::class));
        $this->app->make(Dashboard::class)->add('automation_pro', function (User $user): array {
            $open = $this->app->make(Approvals::class)->of($user, true)->count();

            return $open === 0 ? [] : [['label' => 'automation_pro:dashboard.open', 'value' => (string) $open, 'href' => route('automation_pro.approvals.index', absolute: false)]];
        });
        // Also of a company that has the module off: what was asked does not stay for ever.
        Artisan::command('projektrack:automation:prune-approvals', function (): void {
            foreach (Tenant::query()->get() as $tenant) {
                rescue(fn () => app(TenantContext::class)->run($tenant, fn (): int => Approval::prune()));
            }
        })->purpose('Delete approvals that rules asked for more than a year ago');
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('projektrack:automation:prune-approvals')->dailyAt('04:15')->withoutOverlapping(30));
    }
}
