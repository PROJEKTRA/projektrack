<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work;

use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\Models\User;
use App\Search\Search;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Projects\Contracts\PlanSources;
use Modules\Projects\Contracts\ProjectDates;
use Modules\Projects\Contracts\TemplateParts;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Contracts\TimeEntryDropped;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Fields;
use Modules\Work\Domain\Filters;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\IssuesOnWorkflows;
use Modules\Work\Domain\IssueTimes;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\OwnDay;
use Modules\Work\Domain\Sprints;
use Modules\Work\Domain\TasksInPlan;
use Modules\Work\Domain\TasksInTemplate;
use Modules\Work\Domain\WorkAutomation;
use Modules\Workflow\Contracts\WorkflowItems;

/**
 * Tasks, boards, backlog and sprints (PRD 5.9).
 */
class WorkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WorkflowItems::class, IssuesOnWorkflows::class);
        $this->app->scoped(IssueTypes::class);
        $this->app->scoped(Access::class);
        $this->app->scoped(Fields::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        Event::listen(TimeEntryDropped::class, fn (TimeEntryDropped $event) => $this->app->make(IssueTimes::class)->dropped($event));
        $this->app->make(Automations::class)->add('work', WorkAutomation::class);
        $this->app->make(DayHints::class)->add('work', fn (User $user, string $date): array => $this->app->make(OwnDay::class)->hints($user, $date));
        $this->app->make(PlanSources::class)->add('work', 'issue', TasksInPlan::class);
        $this->app->make(TemplateParts::class)->add('work', TasksInTemplate::class);
        $this->app->make(ProjectDates::class)->add('work', fn (User $viewer, array $ids, string $from, string $to): array => $this->app->make(Sprints::class)->between(array_values(array_filter($ids, fn (string $id): bool => $this->app->make(Access::class)->may($viewer, 'work.view', $id))), $from, $to));
        $this->app->make(Dashboard::class)->add('work', fn (User $user): array => in_array('work.view', $this->app->make(Permissions::class)->anywhere($user), true)
            ? [['label' => 'work:dashboard.mine', 'value' => (string) $this->app->make(Access::class)->visible(Issue::query(), $user)->where('assignee_id', $user->id)->where('status_category', '!=', 'done')->count(), 'href' => route('work.index', ['assignee' => 'me'], false)], ...$this->app->make(Filters::class)->cards($user)]
            : []);
        $this->app->make(Search::class)->add('work', function (User $user, string $words): array {
            $reader = $this->app->make(IssueReader::class);
            $found = $reader->filter($this->app->make(Access::class)->visible(Issue::query(), $user), ['q' => $words], $user)->orderByDesc('updated_at')->orderBy('id')->limit(Search::MOST)->get();

            return array_map(fn (array $row): array => ['id' => $row['id'], 'title' => $row['title'], 'hint' => $row['key'], 'href' => route('work.show', $row['id'], false)], $reader->rows($found));
        });
    }
}
