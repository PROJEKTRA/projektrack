<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences;

use App\Assistant\Actions;
use App\Authorization\StandIns;
use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\User;
use App\Privacy\PersonalRecords;
use App\SavedViews\ListSource;
use App\Settings\CountryChanging;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Users\PersonReturned;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\Absences\Contracts\HolidayRegions;
use Modules\Absences\Domain\AbsenceAutomation;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\AwayToday;
use Modules\Absences\Domain\DaysOfCompany;
use Modules\Absences\Domain\DaysOfRegions;
use Modules\Absences\Domain\Deputies;
use Modules\Absences\Domain\HoursOfTeam;
use Modules\Absences\Domain\OutOfOffice;
use Modules\Absences\Domain\PersonalAbsences;
use Modules\Absences\Domain\TimesheetDaysOff;
use Modules\Absences\Domain\UsualTimes;
use Modules\Absences\Domain\UsualWeek;
use Modules\Absences\Domain\WorkCalendar;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Absences\Http\AskAbsence;
use Modules\Absences\Http\TeamViews;
use Modules\Timesheets\Contracts\CompanyDays;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\PublicHolidays;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Work\Contracts\Availability;
use Modules\Work\Contracts\Cover;

/**
 * Absence calendar (S-0998).
 */
class AbsencesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalAbsences::class], PersonalRecords::TAG);
        $this->app->tag([TeamViews::class], ListSource::TAG);
        $this->app->bind(DaysOff::class, TimesheetDaysOff::class);
        $this->app->bind(CompanyDays::class, DaysOfCompany::class);
        $this->app->bind(PublicHolidays::class, TimesheetDaysOff::class);
        $this->app->bind(HolidayRegions::class, DaysOfRegions::class);
        $this->app->bind(TeamHours::class, HoursOfTeam::class);
        $this->app->bind(Availability::class, OutOfOffice::class);
        $this->app->bind(Cover::class, AwayToday::class);
        $this->app->bind(StandIns::class, Deputies::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('time', ['absence_requests', 'absence_days', 'absence_allowances', 'absence_regions', 'absence_company_days', 'absence_working_times', 'absence_usual_weeks', 'absence_region_changes', 'absence_time_adjustments', 'absence_away_periods', 'absence_approvers', 'absence_pay_statuses']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(Actions::class)->add(AskAbsence::class);
        Event::listen(PersonReturned::class, fn (PersonReturned $event) => $this->app->make(WorkingTimes::class)->returned($event));
        $this->app->make(Automations::class)->add('absences', AbsenceAutomation::class);
        // S-1787: the holidays of another country do not count here.
        Event::listen(CountryChanging::class, function (CountryChanging $changing): void {
            if (isset($this->app->make(Settings::class)->definitions()['absences'])) {
                $this->app->make(UsualTimes::class)->leaveRegion($changing->country, $changing->actor);
            }
        });
        // S-1788: once something was counted by the holidays, others need a first day, which the page of all settings does not ask for.
        Event::listen(SettingsSaving::class, function (SettingsSaving $saving): void {
            if ($saving->component === 'absences' && $saving->from === null && $saving->values['region'] !== $this->app->make(WorkCalendar::class)->region() && $this->app->make(UsualTimes::class)->regionNeedsDay()) {
                throw ValidationException::withMessages(['region' => __('absences:errors.region_page')]);
            }
        });
        $this->app->make(Dashboard::class)->step('absences', 'absences:dashboard.step', fn (): string => route('absences.usual.index', absolute: false), fn (): bool => UsualWeek::query()->exists() || $this->app->make(WorkCalendar::class)->region() !== 'none');
        $this->app->make(Dashboard::class)->add('absences', function (User $user): array {
            $cards = [];
            if ($user->can('absences.request')) {
                $left = $this->app->make(Absences::class)->balance($user->id, (int) substr($this->app->make(WorkCalendar::class)->today(), 0, 4));
                $days = $left['left'] / 2 + ($left['minutes']['left'] ?? 0) / ($left['day_minutes'] ?? 480);
                $cards[] = ['label' => 'absences:dashboard.left', 'value' => rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.'), 'href' => route('absences.index', absolute: false)];
            }
            if ($this->app->make(Absences::class)->decides($user)) {
                $cards[] = ['label' => 'absences:dashboard.approvals', 'value' => (string) $this->app->make(Absences::class)->pendingFor($user)->count(), 'href' => route('absences.approvals.index', absolute: false)];
            }

            return $cards;
        });
    }
}
