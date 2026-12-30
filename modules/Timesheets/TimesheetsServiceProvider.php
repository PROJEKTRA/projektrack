<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets;

use App\Ai\UseCase;
use App\Ai\UseCases;
use App\Assistant\Actions;
use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Figures\FigureList;
use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Search\SearchSource;
use App\Settings\SettingsSaving;
use App\Tenancy\TenantContext;
use App\Update\Kept;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\LateBookings;
use Modules\Projects\Contracts\PackageUse;
use Modules\Projects\Contracts\PeopleMinutes;
use Modules\Rates\Contracts\JobRoleUse;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\BookingRoleGiven;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\CompanyDays;
use Modules\Timesheets\Contracts\DayHints;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\PeoplePrivacy;
use Modules\Timesheets\Contracts\PublicHolidays;
use Modules\Timesheets\Contracts\RatesSetByHand;
use Modules\Timesheets\Contracts\SubmittedTime;
use Modules\Timesheets\Contracts\TaskTimer;
use Modules\Timesheets\Contracts\TaskTimes;
use Modules\Timesheets\Contracts\TimeBooking;
use Modules\Timesheets\Contracts\TimeEntryState;
use Modules\Timesheets\Contracts\WorkedTime;
use Modules\Timesheets\Domain\ApprovedEntries;
use Modules\Timesheets\Domain\EntryTotals;
use Modules\Timesheets\Domain\KeptTime;
use Modules\Timesheets\Domain\NoBookingRoles;
use Modules\Timesheets\Domain\NoDaysOff;
use Modules\Timesheets\Domain\NoRatesByHand;
use Modules\Timesheets\Domain\NoTaskTimes;
use Modules\Timesheets\Domain\OwnFigures;
use Modules\Timesheets\Domain\PackageUsage;
use Modules\Timesheets\Domain\PersonalTime;
use Modules\Timesheets\Domain\PrivacyOfPeople;
use Modules\Timesheets\Domain\RoleHistory;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\TimesheetAutomation;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Timesheets\Domain\WeekdaysOnly;
use Modules\Timesheets\Domain\WeeklyHours;
use Modules\Timesheets\Http\BookTime;
use Modules\Timesheets\Http\TimeSearchSource;

/**
 * Time tracking (S-0944, S-0945, S-0947, S-0948).
 */
class TimesheetsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([KeptTime::class], Kept::TAG);
        $this->app->tag([PersonalTime::class], PersonalRecords::TAG);
        $this->app->singleton(DayHints::class);
        $this->app->bind(BookedTime::class, EntryTotals::class);
        $this->app->bind(LateBookings::class, EntryTotals::class);
        $this->app->bind(PackageUse::class, PackageUsage::class);
        $this->app->bind(ApprovedMinutes::class, EntryTotals::class);
        $this->app->bind(PeopleMinutes::class, EntryTotals::class);
        $this->app->bind(WorkedTime::class, EntryTotals::class);
        $this->app->bind(ApprovedTime::class, ApprovedEntries::class);
        $this->app->bind(TimeEntryState::class, ApprovedEntries::class);
        $this->app->bind(SubmittedTime::class, ApprovedEntries::class);
        $this->app->bind(TimeBooking::class, Timesheets::class);
        $this->app->bind(TaskTimer::class, Timers::class);
        // The absences module rebinds this (S-0998).
        $this->app->bind(PeoplePrivacy::class, PrivacyOfPeople::class);
        $this->app->bindIf(CompanyDays::class, WeekdaysOnly::class);
        $this->app->bindIf(DaysOff::class, NoDaysOff::class);
        $this->app->bindIf(TaskTimes::class, NoTaskTimes::class);
        $this->app->bindIf(RatesSetByHand::class, NoRatesByHand::class);
        $this->app->bindIf(BookingRoles::class, NoBookingRoles::class);
        $this->app->bindIf(PublicHolidays::class, NoDaysOff::class);
        // Time and timers that keep a work role from being deleted (S-1746).
        $this->app->tag([RoleHistory::class], JobRoleUse::TAG);
        // Time typed into the command palette (S-1847).
        $this->app->tag([TimeSearchSource::class], SearchSource::TAG);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('time', ['time_entries', 'time_entry_changes', 'time_periods', 'timers', 'recurring_bookings', 'recurring_booking_answers', 'captured_times', 'utilization_targets'], ['projects'], fn (): int => TimeEntry::query()->where('status', 'approved')->count());
        Event::listen(BookingRoleGiven::class, fn (BookingRoleGiven $event) => $this->app->make(Timesheets::class)->joinRows($event->userId, $event->projectId));
        $this->app->make(UseCases::class)->add(new UseCase('timesheets.improve', 'financial', ['texts']));
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(BookTime::class);
        $this->app->make(Automations::class)->add('timesheets', TimesheetAutomation::class);
        // S-2037: once the choice is kept, everybody hears of it, whichever page or call changed it.
        Event::listen(SettingsSaving::class, function (SettingsSaving $saving): void {
            $privacy = $this->app->make(PrivacyOfPeople::class);
            if ($saving->component === 'timesheets') {
                [$before, $least] = [$privacy->step(), $privacy->least()];
                $tenant = $this->app->make(TenantContext::class)->current();
                defer(fn () => $this->app->make(TenantContext::class)->run($tenant, function () use ($before, $least): void {
                    $privacy = $this->app->make(PrivacyOfPeople::class);
                    if ($privacy->step() !== $before) {
                        $privacy->tell();
                    } elseif ($privacy->least() < $least) {
                        $privacy->tell(fewer: true);
                    }
                }));
            }
        });
        OwnFigures::addTo($this->app->make(FigureList::class));
        $this->app->make(Dashboard::class)->step('timesheets', 'timesheets:dashboard.step', fn (): string => route('timesheets.index', absolute: false), fn (): bool => TimeEntry::query()->exists());
        $this->app->make(Dashboard::class)->add('timesheets', function (User $user): array {
            $cards = [];
            if ($user->can('timesheets.view')) {
                [$from, $to] = Timesheets::week(now($user->timezone ?? $this->app->make(TenantContext::class)->current()->timezone)->toDateString());
                $minutes = (int) TimeEntry::query()->where('user_id', $user->id)->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->sum('duration_minutes');
                $cards[] = ['label' => 'timesheets:dashboard.week', 'value' => sprintf('%s%d:%02d', $minutes < 0 ? '-' : '', intdiv(abs($minutes), 60), abs($minutes) % 60), 'href' => route('timesheets.index', absolute: false)];
            }
            if ($this->app->make(Timesheets::class)->decides($user)) {
                $cards[] = ['label' => 'timesheets:dashboard.approvals', 'value' => (string) $this->app->make(Timesheets::class)->pendingFor($user)->count(), 'href' => route('timesheets.approvals.index', absolute: false)];
            }

            return $cards;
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
