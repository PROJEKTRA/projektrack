<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work;

use App\Assistant\Actions;
use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\NoticeGuard;
use App\Privacy\PersonalRecords;
use App\Samples\SampleSource;
use App\SavedViews\ListSource;
use App\Search\SearchSource;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Projects\Contracts\PlanSources;
use Modules\Projects\Contracts\ProjectDates;
use Modules\Projects\Contracts\TemplateParts;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Contracts\TaskTimeBooked;
use Modules\Timesheets\Contracts\TaskTimes;
use Modules\Timesheets\Contracts\TimeEntryDropped;
use Modules\Work\Contracts\Availability;
use Modules\Work\Contracts\Cover;
use Modules\Work\Contracts\Figures;
use Modules\Work\Contracts\ProductTasks;
use Modules\Work\Contracts\Releases;
use Modules\Work\Contracts\TaskChoices;
use Modules\Work\Contracts\TaskPanel;
use Modules\Work\Contracts\Tasks;
use Modules\Work\Contracts\TimeLabels;
use Modules\Work\Contracts\WayApprovals;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Counting;
use Modules\Work\Domain\EverybodyHere;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Filters;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueGuard;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueSearchSource;
use Modules\Work\Domain\IssuesOnWorkflows;
use Modules\Work\Domain\IssueTimes;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\KeyAndTitle;
use Modules\Work\Domain\NoPanel;
use Modules\Work\Domain\NoReleases;
use Modules\Work\Domain\NoWayApprovals;
use Modules\Work\Domain\OwnDay;
use Modules\Work\Domain\PersonalTasks;
use Modules\Work\Domain\SampleTasks;
use Modules\Work\Domain\Sprints;
use Modules\Work\Domain\TaskFinder;
use Modules\Work\Domain\TasksForModules;
use Modules\Work\Domain\TasksInPlan;
use Modules\Work\Domain\TasksInTemplate;
use Modules\Work\Domain\TasksInWeek;
use Modules\Work\Domain\TasksOfProducts;
use Modules\Work\Domain\WorkAutomation;
use Modules\Work\Http\BoardViews;
use Modules\Work\Http\ChangeTask;
use Modules\Work\Http\CreateTask;
use Modules\Workflow\Contracts\WorkflowItems;

/**
 * Tasks, boards, backlog and sprints (PRD 5.9).
 */
class WorkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalTasks::class], PersonalRecords::TAG);
        $this->app->tag([SampleTasks::class], SampleSource::TAG);
        $this->app->bindIf(Availability::class, EverybodyHere::class);
        $this->app->bindIf(Cover::class, EverybodyHere::class);
        // The module with products answers for releases and asks for figures and tasks (ADR-0014).
        $this->app->bindIf(Releases::class, NoReleases::class);
        $this->app->bind(Figures::class, Counting::class);
        $this->app->bind(ProductTasks::class, TasksOfProducts::class);
        $this->app->bind(WorkflowItems::class, IssuesOnWorkflows::class);
        $this->app->bind(TaskChoices::class, TaskFinder::class);
        // For modules with a record of their own beside a task (ADR-0012).
        $this->app->bind(Tasks::class, TasksForModules::class);
        $this->app->bindIf(WayApprovals::class, NoWayApprovals::class);
        $this->app->bindIf(TaskPanel::class, NoPanel::class);
        $this->app->bindIf(TimeLabels::class, KeyAndTitle::class);
        $this->app->bind(TaskTimes::class, TasksInWeek::class);
        $this->app->scoped(IssueTypes::class);
        $this->app->scoped(Access::class);
        $this->app->scoped(Fields::class);
        // Tasks in the global search (PRD-CORE-08).
        $this->app->tag([IssueSearchSource::class], SearchSource::TAG);
        // The list under a name (S-1808, S-1809).
        $this->app->tag([BoardViews::class], ListSource::TAG);
        // The daily digest asks again whether a person may still open a task.
        $this->app->tag([IssueGuard::class], NoticeGuard::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('projects', ['work_projects', 'issue_types', 'issue_type_projects', 'sprints', 'issues', 'issue_events', 'issue_comments', 'issue_links', 'issue_watchers', 'issue_labels', 'issue_files', 'boards', 'issue_times', 'custom_fields', 'custom_field_values', 'work_filters', 'work_filter_tiles', 'issue_checks']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(CreateTask::class, ChangeTask::class);
        Event::listen(TaskTimeBooked::class, fn (TaskTimeBooked $event) => $this->app->make(IssueTimes::class)->booked($event));
        Event::listen(TimeEntryDropped::class, fn (TimeEntryDropped $event) => $this->app->make(IssueTimes::class)->dropped($event));
        $this->app->make(Automations::class)->add('work', WorkAutomation::class);
        $this->app->make(DayHints::class)->add('work', fn (User $user, string $date): array => $this->app->make(OwnDay::class)->hints($user, $date));
        $this->app->make(PlanSources::class)->add('work', 'issue', TasksInPlan::class);
        $this->app->make(TemplateParts::class)->add('work', TasksInTemplate::class);
        $this->app->make(ProjectDates::class)->add('work', fn (User $viewer, array $ids, string $from, string $to): array => $this->app->make(Sprints::class)->between(array_values(array_filter($ids, fn (string $id): bool => $this->app->make(Access::class)->may($viewer, 'work.view', $id))), $from, $to));
        $this->app->make(Dashboard::class)->add('work', fn (User $user): array => in_array('work.view', $this->app->make(Permissions::class)->anywhere($user), true)
            ? [['label' => 'work:dashboard.mine', 'value' => (string) $this->app->make(Access::class)->visible(Issue::query(), $user)->where('assignee_id', $user->id)->where('status_category', '!=', 'done')->count(), 'href' => route('work.index', ['assignee' => 'me'], false)], ...$this->app->make(Filters::class)->cards($user)]
            : []);
        $this->app->make(Dashboard::class)->tasks('work', fn (User $user): ?array => in_array('work.view', $this->app->make(Permissions::class)->anywhere($user), true)
            ? $this->app->make(OwnDay::class)->ahead($user)
            : null);
        // Also where tasks are switched off: what was deleted ends all the same.
        Artisan::command('projektrack:work:prune', function (): void {
            foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
                try {
                    app(TenantContext::class)->run($tenant, fn () => app(Issues::class)->prune());
                } catch (\Throwable $e) {
                    // One company does not hold up the others.
                    report($e);
                }
            }
        })->purpose('Remove tasks and comments for good that were deleted long ago');
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('projektrack:work:prune')->dailyAt('04:20')->withoutOverlapping(60);
        });
    }
}
