<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets;

use App\Ai\UseCase;
use App\Ai\UseCases;
use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\Models\User;
use App\Search\Search;
use App\Tenancy\TenantContext;
use Illuminate\Support\ServiceProvider;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\PublicHolidays;
use Modules\Timesheets\Contracts\TimeBooking;
use Modules\Timesheets\Contracts\TimeEntryState;
use Modules\Timesheets\Contracts\WorkedTime;
use Modules\Timesheets\Domain\ApprovedEntries;
use Modules\Timesheets\Domain\EntryTotals;
use Modules\Timesheets\Domain\NoDaysOff;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\TimesheetAutomation;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Timesheets\Domain\WeeklyHours;

/**
 * Time tracking (S-0944, S-0945, S-0947, S-0948).
 */
class TimesheetsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DayHints::class);
        $this->app->bind(BookedTime::class, EntryTotals::class);
        $this->app->bind(ApprovedMinutes::class, EntryTotals::class);
        $this->app->bind(WorkedTime::class, EntryTotals::class);
        $this->app->bind(ApprovedTime::class, ApprovedEntries::class);
        $this->app->bind(TimeEntryState::class, ApprovedEntries::class);
        $this->app->bind(TimeBooking::class, Timesheets::class);
        // The absences module rebinds this (S-0998).
        $this->app->bindIf(DaysOff::class, NoDaysOff::class);
        $this->app->bindIf(PublicHolidays::class, NoDaysOff::class);
    }

    public function boot(): void
    {
        $this->app->make(UseCases::class)->add(new UseCase('timesheets.improve', 'financial', ['texts']));
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Automations::class)->add('timesheets', TimesheetAutomation::class);
        $this->app->make(Dashboard::class)->step('timesheets', 'timesheets:dashboard.step', fn (): string => route('timesheets.index', absolute: false), fn (): bool => TimeEntry::query()->exists());
        $this->app->make(Dashboard::class)->add('timesheets', function (User $user): array {
            $cards = [];
            if ($user->can('timesheets.view')) {
                [$from, $to] = Timesheets::week(now($user->timezone ?? $this->app->make(TenantContext::class)->current()->timezone)->toDateString());
                $minutes = (int) TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->sum('duration_minutes');
                $cards[] = ['label' => 'timesheets:dashboard.week', 'value' => sprintf('%s%d:%02d', $minutes < 0 ? '-' : '', intdiv(abs($minutes), 60), abs($minutes) % 60), 'href' => route('timesheets.index', absolute: false)];
            }
            if (in_array('timesheets.approve', $this->app->make(Permissions::class)->anywhere($user), true)) {
                $cards[] = ['label' => 'timesheets:dashboard.approvals', 'value' => (string) $this->app->make(Timesheets::class)->pendingFor($user)->count(), 'href' => route('timesheets.approvals.index', absolute: false)];
            }

            return $cards;
        });
        // Work packages to book on; the palette offers the entry itself (PRD-TIME-03).
        $this->app->make(Search::class)->add('timesheets', function (User $user, string $words): array {
            if (! $user->can('timesheets.book')) {
                return [];
            }
            $today = now($user->timezone ?? $this->app->make(TenantContext::class)->current()->timezone)->toDateString();
            $parts = preg_split('/\s+/', mb_strtolower($words), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $hits = [];
            foreach ($this->app->make(ProjectDirectory::class)->bookable($user->id, $today) as $package) {
                $text = mb_strtolower("{$package['project']} {$package['code']} {$package['name']}");
                if (array_all($parts, fn (string $part): bool => str_contains($text, $part))) {
                    $hits[] = ['id' => $package['id'], 'title' => "{$package['code']} {$package['name']}", 'hint' => $package['project'], 'href' => null];
                }
            }

            return array_slice($hits, 0, Search::MOST);
        });
        // Own hours; an approver of the whole company sees the team.
        $this->app->make(Dashboard::class)->chart('timesheets', function (User $user): ?array {
            if (! $user->can('timesheets.view')) {
                return null;
            }
            $team = $this->app->make(Permissions::class)->allows($user, 'timesheets.approve');
            $weeks = $this->app->make(WeeklyHours::class)->last(now($user->timezone ?? $this->app->make(TenantContext::class)->current()->timezone)->toDateString(), $team ? null : $user);

            return [
                'key' => 'timesheets.weeks',
                'title' => $team ? 'timesheets:dashboard.chart_team' : 'timesheets:dashboard.chart_own',
                'unit' => 'minutes',
                'href' => route('timesheets.index', absolute: false),
                'labels' => $weeks['labels'],
                'series' => [
                    ['label' => 'timesheets:dashboard.billable', 'values' => $weeks['billable']],
                    ['label' => 'timesheets:dashboard.not_billable', 'values' => $weeks['other']],
                ],
            ];
        });
    }
}
