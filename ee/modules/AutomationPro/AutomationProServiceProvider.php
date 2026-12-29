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
use App\Models\User;
use App\Privacy\PersonalRecords;
use Illuminate\Support\ServiceProvider;
use Modules\AutomationPro\Domain\Accounts;
use Modules\AutomationPro\Domain\AiStep;
use Modules\AutomationPro\Domain\Approvals;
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
    }
}
