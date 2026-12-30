<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects;

use App\Ai\UseCase;
use App\Ai\UseCases;
use App\Assistant\Actions;
use App\Authorization\ProjectMemberships;
use App\Automation\Automations;
use App\Backup\QueuedMails;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Doctor\FindingSource;
use App\Figures\FigureList;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Privacy\ContactRecords;
use App\Privacy\PersonalRecords;
use App\Samples\Samples;
use App\Samples\SampleSource;
use App\SavedViews\ListSource;
use App\Search\SearchSource;
use App\Settings\CompanyBasics;
use App\Settings\CountryChanging;
use App\Tenancy\TenantContext;
use App\Users\InvitationChoices;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Crm\Contracts\ClientEvents;
use Modules\Crm\Contracts\ClientRoundings;
use Modules\Crm\Contracts\ProspectHold;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\BudgetWatch;
use Modules\Projects\Contracts\CompletionCost;
use Modules\Projects\Contracts\ContractBilling;
use Modules\Projects\Contracts\ContractHours;
use Modules\Projects\Contracts\ContractRates;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Contracts\LateBookings;
use Modules\Projects\Contracts\PackageUse;
use Modules\Projects\Contracts\PeopleMinutes;
use Modules\Projects\Contracts\PlanSources;
use Modules\Projects\Contracts\ProjectDates;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Projects\Contracts\ProjectOrigin;
use Modules\Projects\Contracts\ProjectStarter;
use Modules\Projects\Contracts\PurchasedCosts;
use Modules\Projects\Contracts\RebilledExpenses;
use Modules\Projects\Contracts\ServiceCategories;
use Modules\Projects\Contracts\TemplateParts;
use Modules\Projects\Contracts\WorkValues;
use Modules\Projects\Domain\Budgets;
use Modules\Projects\Domain\Categories;
use Modules\Projects\Domain\CheckCountry;
use Modules\Projects\Domain\ContactStatusReports;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Directory;
use Modules\Projects\Domain\History;
use Modules\Projects\Domain\HoursOfContract;
use Modules\Projects\Domain\Members;
use Modules\Projects\Domain\Memberships;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\NoBookedTime;
use Modules\Projects\Domain\NoCompletionCost;
use Modules\Projects\Domain\NoContractBilling;
use Modules\Projects\Domain\NoContractRates;
use Modules\Projects\Domain\NoFigures;
use Modules\Projects\Domain\NoJobRoleCatalog;
use Modules\Projects\Domain\NoOrigin;
use Modules\Projects\Domain\NoPackageUse;
use Modules\Projects\Domain\NothingPurchased;
use Modules\Projects\Domain\NothingRebilled;
use Modules\Projects\Domain\PersonalProjects;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectAutomation;
use Modules\Projects\Domain\ProjectEvents;
use Modules\Projects\Domain\ProjectFigures;
use Modules\Projects\Domain\ProjectSearchSource;
use Modules\Projects\Domain\ProspectProjects;
use Modules\Projects\Domain\QueuedStatusReports;
use Modules\Projects\Domain\RoleAssignments;
use Modules\Projects\Domain\Roundings;
use Modules\Projects\Domain\SampleProjects;
use Modules\Projects\Domain\Starter;
use Modules\Projects\Domain\StatusReport;
use Modules\Projects\Domain\StatusReportDraft;
use Modules\Projects\Domain\StatusReportFindings;
use Modules\Projects\Domain\StatusReportRetention;
use Modules\Projects\Domain\WorkPackage;
use Modules\Projects\Http\CreateProject;
use Modules\Projects\Http\PortfolioViews;
use Modules\Rates\Contracts\JobRoleUse;

/**
 * Projects, contracts and work packages (S-0940, S-0941, S-0942).
 */
class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SampleProjects::class], SampleSource::TAG);
        $this->app->tag([PersonalProjects::class], PersonalRecords::TAG);
        $this->app->tag([ContactStatusReports::class], ContactRecords::TAG);
        $this->app->singleton(ProjectMemberships::class, Memberships::class);
        $this->app->bind(ProjectDirectory::class, Directory::class);
        $this->app->singleton(PlanSources::class);
        $this->app->singleton(TemplateParts::class);
        $this->app->singleton(ProjectDates::class);
        $this->app->bind(BudgetWatch::class, Budgets::class);
        $this->app->bind(ContractHours::class, HoursOfContract::class);
        $this->app->scoped(Categories::class);
        $this->app->scoped(ServiceCategories::class, fn (): ServiceCategories => $this->app->make(Categories::class));
        $this->app->bind(ProjectStarter::class, Starter::class);
        // The rounding on the page of a client (S-1836).
        $this->app->bind(ClientRoundings::class, Roundings::class);
        $this->app->tag([ProspectProjects::class], ProspectHold::TAG);
        // Projects in the global search (PRD-CORE-08).
        $this->app->tag([ProjectSearchSource::class], SearchSource::TAG);
        $this->app->tag([ProjectEvents::class], ClientEvents::TAG);
        // The list under a name (S-1808, S-1809).
        $this->app->tag([PortfolioViews::class], ListSource::TAG);
        // The seals of approved status reports (BL-118).
        $this->app->tag([StatusReportFindings::class], FindingSource::TAG);
        // Mails of status reports queued at a backup are not sent after a restore (BL-036).
        $this->app->tag([QueuedStatusReports::class], QueuedMails::TAG);
        // Quotes rebind this (S-0997).
        $this->app->bindIf(ProjectOrigin::class, NoOrigin::class);
        $this->app->bindIf(JobRoleCatalog::class, NoJobRoleCatalog::class);
        // Work packages assigned to a work role, removed with it (S-1746).
        $this->app->tag([RoleAssignments::class], JobRoleUse::TAG);
        $this->app->bindIf(ContractBilling::class, NoContractBilling::class);
        $this->app->bindIf(ContractRates::class, NoContractRates::class);
        // The time tracking module rebinds this.
        $this->app->bindIf(BookedTime::class, NoBookedTime::class);
        $this->app->bindIf(LateBookings::class, NoBookedTime::class);
        $this->app->bindIf(PeopleMinutes::class, NoBookedTime::class);
        $this->app->bindIf(PackageUse::class, NoPackageUse::class);
        // Time tracking, rates and invoicing rebind these (S-0942, S-0944, S-0945).
        $this->app->bindIf(ApprovedMinutes::class, NoFigures::class);
        $this->app->bindIf(WorkValues::class, NoFigures::class);
        $this->app->bindIf(BilledWork::class, NoFigures::class);
        // Incoming invoices rebind this (PRD-INV-14).
        $this->app->bindIf(PurchasedCosts::class, NothingPurchased::class);
        $this->app->bindIf(RebilledExpenses::class, NothingRebilled::class);
        // Earned value rebinds this (S-1921).
        $this->app->bindIf(CompletionCost::class, NoCompletionCost::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('projects', ['projects', 'project_members', 'contracts', 'contract_role_quotas', 'client_roundings', 'service_categories', 'work_packages', 'contract_budget_alerts', 'work_package_assignees', 'milestones', 'plan_dependencies', 'project_templates', 'project_fields', 'project_field_values', 'project_status_reports', 'project_status_report_deliveries', 'work_package_roles', 'project_checks', 'project_health_rules'], ['customers'], fn (): int => StatusReport::query()->where('status', 'approved')->count());
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(CreateProject::class);
        $this->loadViewsFrom(__DIR__.'/resources/views', 'projects');
        Artisan::command('projektrack:status-reports:prune', function (): int {
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    app(TenantContext::class)->run($tenant, function (): void {
                        // A switched-off module rests.
                        if (app(TenantModules::class)->isEnabled('projects')) {
                            app(StatusReportRetention::class)->prune();
                        }
                    });
                } catch (\Throwable $e) {
                    // One company that fails must not stop the others.
                    report($e);
                }
            }

            return 0;
        })->purpose('Empty the notes of mailed status reports after 90 days and the addresses after 365 days');
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('projektrack:status-reports:prune')->dailyAt('04:50')->withoutOverlapping(30));
        // A suggestion of text for a draft status report; what goes to a customer waits for a person (ADR-0009).
        $this->app->make(UseCases::class)->add(new UseCase(StatusReportDraft::USE, 'customer', ['hours'], ['texts'], fields: true));
        $this->app->make(Automations::class)->add('projects', ProjectAutomation::class);
        ProjectFigures::addTo($this->app->make(FigureList::class));
        $this->app->make(ProjectDates::class)->add('projects', fn (User $viewer, array $ids, string $from, string $to): array => array_values(Milestone::query()->whereIn('project_id', $ids)->where('status', 'open')->whereDate('due_date', '>=', $from)->whereDate('due_date', '<=', $to)->orderBy('due_date')->limit(50)->get()
            ->map(fn (Milestone $m): array => ['kind' => 'milestone', 'name' => $m->name, 'project_id' => $m->project_id, 'from' => $m->due_date->toDateString(), 'to' => $m->due_date->toDateString()])->all()));
        // S-1789: an invitation can bring the projects of the new person along.
        $this->app->make(InvitationChoices::class)->add('projects', 'projects', fn (User $actor): ?array => $this->app->make(Members::class)->offer($actor), fn (User $actor, User $person, mixed $chosen): array => $this->app->make(Members::class)->invite($actor, $person, $chosen));
        Event::listen(CountryChanging::class, CheckCountry::class);
        // S-1787: amounts of the company, so its currency stays.
        $this->app->make(CompanyBasics::class)->lock('currency', fn (): bool => Project::query()->whereNotNull('budget_minor')->exists() || WorkPackage::query()->whereNotNull('planned_cost_minor')->exists() || Contract::query()->whereNotNull('budget_minor')->exists());
        $this->app->make(Dashboard::class)->step('projects', 'projects:dashboard.step', fn (): string => route('projects.index', absolute: false), fn (): bool => Samples::without(Project::query())->exists());
        $this->app->make(Dashboard::class)->events('projects', fn (User $user): array => array_map(fn (array $e): array => [
            'id' => (string) $e['entry']['seq'], 'at' => $e['entry']['occurred_at'], 'actor' => $e['entry']['actor']['name'],
            'by' => 'core:audit.actor.'.(in_array($e['entry']['actor']['type'], ['system', 'guest'], true) ? $e['entry']['actor']['type'] : 'unknown'),
            'text' => "projects:history.{$e['entry']['action']}", 'kind' => "projects:history.object.{$e['entry']['object']['type']}",
            'object' => $e['entry']['object']['type'] === 'project' ? null : $e['entry']['object']['label'],
            'place' => "{$e['project']['number']} {$e['project']['name']}", 'href' => route('projects.history', $e['project']['id'], absolute: false),
        ], app(History::class)->latest($user)));
        $this->app->make(Dashboard::class)->add('projects', fn (User $user): array => $user->can('projects.view') ? [['label' => 'projects:dashboard.active', 'value' => (string) Project::query()->where('status', 'active')->count(), 'href' => route('projects.index', absolute: false)]] : []);
    }
}
