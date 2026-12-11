<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects;

use App\Authorization\ProjectMemberships;
use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\Models\User;
use App\Search\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\ServiceProvider;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Contracts\PlanSources;
use Modules\Projects\Contracts\ProjectDates;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Projects\Contracts\ProjectOrigin;
use Modules\Projects\Contracts\ProjectStarter;
use Modules\Projects\Contracts\PurchasedCosts;
use Modules\Projects\Contracts\TemplateParts;
use Modules\Projects\Contracts\WorkValues;
use Modules\Projects\Domain\Budgets;
use Modules\Projects\Domain\Directory;
use Modules\Projects\Domain\Memberships;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\NoBookedTime;
use Modules\Projects\Domain\NoFigures;
use Modules\Projects\Domain\NoOrigin;
use Modules\Projects\Domain\NothingPurchased;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectAutomation;
use Modules\Projects\Domain\Projects;
use Modules\Projects\Domain\Starter;

/**
 * Projects, contracts and work packages (S-0940, S-0941, S-0942).
 */
class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProjectMemberships::class, Memberships::class);
        $this->app->bind(ProjectDirectory::class, Directory::class);
        $this->app->singleton(PlanSources::class);
        $this->app->singleton(TemplateParts::class);
        $this->app->singleton(ProjectDates::class);
        $this->app->bind(BudgetWatch::class, Budgets::class);
        $this->app->bind(ProjectStarter::class, Starter::class);
        // Quotes rebind this (S-0997).
        $this->app->bindIf(ProjectOrigin::class, NoOrigin::class);
        // The time tracking module rebinds this.
        $this->app->bindIf(BookedTime::class, NoBookedTime::class);
        // Time tracking, rates and invoicing rebind these (S-0942, S-0944, S-0945).
        $this->app->bindIf(ApprovedMinutes::class, NoFigures::class);
        $this->app->bindIf(WorkValues::class, NoFigures::class);
        $this->app->bindIf(BilledWork::class, NoFigures::class);
        // Incoming invoices rebind this (PRD-INV-14).
        $this->app->bindIf(PurchasedCosts::class, NothingPurchased::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'projects');
        $this->app->make(Automations::class)->add('projects', ProjectAutomation::class);
        $this->app->make(ProjectDates::class)->add('projects', fn (User $viewer, array $ids, string $from, string $to): array => array_values(Milestone::query()->whereIn('project_id', $ids)->where('status', 'open')->whereDate('due_date', '>=', $from)->whereDate('due_date', '<=', $to)->orderBy('due_date')->limit(50)->get()
            ->map(fn (Milestone $m): array => ['kind' => 'milestone', 'name' => $m->name, 'project_id' => $m->project_id, 'from' => $m->due_date->toDateString(), 'to' => $m->due_date->toDateString()])->all()));
        $this->app->make(Dashboard::class)->step('projects', 'projects:dashboard.step', fn (): string => route('projects.index', absolute: false), fn (): bool => Project::query()->exists());
        $this->app->make(Dashboard::class)->add('projects', fn (User $user): array => $user->can('projects.view') ? [['label' => 'projects:dashboard.active', 'value' => (string) Project::query()->where('status', 'active')->count(), 'href' => route('projects.index', absolute: false)]] : []);
        $this->app->make(Search::class)->add('projects', fn (User $user, string $words): array => array_values($this->app->make(Projects::class)->visibleTo($user)
            ->where(fn (Builder $q) => $q->whereRaw("lower(name) like ? escape '!'", [Search::like($words)])->orWhereRaw("lower(number) like ? escape '!'", [Search::like($words)]))
            ->orderBy('status')->orderBy('name')->orderBy('id')->limit(Search::MOST)->get()
            ->map(fn (Project $p): array => ['id' => $p->id, 'title' => $p->name, 'hint' => $p->number, 'href' => route('projects.show', $p->id, false)])->all()));
    }
}
