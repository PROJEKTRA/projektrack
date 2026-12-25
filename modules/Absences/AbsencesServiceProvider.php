<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences;

use App\Automation\Automations;
use App\Dashboard\Dashboard;
use App\DataReset\DataAreas;
use App\Models\User;
use App\Privacy\PersonalRecords;
use App\Settings\CountryChanging;
use App\Settings\Settings;
use App\Settings\SettingsSaving;
use App\Users\PersonReturned;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\Absences\Domain\AbsenceAutomation;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\HoursOfTeam;
use Modules\Absences\Domain\OutOfOffice;
use Modules\Absences\Domain\PersonalAbsences;
use Modules\Absences\Domain\TimesheetDaysOff;
use Modules\Absences\Domain\UsualTimes;
use Modules\Absences\Domain\UsualWeek;
use Modules\Absences\Domain\WorkCalendar;
use Modules\Absences\Domain\WorkingTimes;
use Modules\Timesheets\Contracts\DaysOff;
use Modules\Timesheets\Contracts\PublicHolidays;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Work\Contracts\Availability;

/**
 * Absence calendar (S-0998).
 */
class AbsencesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonalAbsences::class], PersonalRecords::TAG);
        $this->app->bind(DaysOff::class, TimesheetDaysOff::class);
        $this->app->bind(PublicHolidays::class, TimesheetDaysOff::class);
        $this->app->bind(TeamHours::class, HoursOfTeam::class);
        $this->app->bind(Availability::class, OutOfOffice::class);
    }

    public function boot(): void
    {
        // What a data reset counts and keeps of this module (S-1743).
        $this->app->make(DataAreas::class)->add('time', ['absence_requests', 'absence_days', 'absence_allowances', 'absence_regions', 'absence_company_days', 'absence_working_times', 'absence_usual_weeks', 'absence_region_changes', 'absence_time_adjustments', 'absence_away_periods', 'absence_approvers', 'absence_pay_statuses']);
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        Event::listen(PersonReturned::class, fn (PersonReturned $event) => $this->app->make(WorkingTimes::class)->returned($event));
        $this->app->make(Automations::class)->add('absences', AbsenceAutomation::class);
        // S-1787: the holidays of another country do not count here.
        Event::listen(CountryChanging::class, function (CountryChanging $changing): void {
            $settings = $this->app->make(Settings::class);
            $region = isset($settings->definitions()['absences']) ? $settings->get('absences.region') : null;
            if (is_string($region) && $region !== 'none' && explode('_', $region)[0] !== strtolower($changing->country)) {
                $usual = $this->app->make(UsualTimes::class);
                $today = $this->app->make(WorkCalendar::class)->today();
                $usual->setRegion(null, 'none', $usual->regionNeedsDay() ? max($today, $usual->earliestRegion() ?? $today) : null, $changing->actor);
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
                $left = $this->app->make(Absences::class)->balance($user->id, (int) substr($this->app->make(WorkCalendar::class)->today(), 0, 4))['left'];
                $cards[] = ['label' => 'absences:dashboard.left', 'value' => rtrim(rtrim(number_format($left / 2, 1, '.', ''), '0'), '.'), 'href' => route('absences.index', absolute: false)];
            }
            if ($this->app->make(Absences::class)->decides($user)) {
                $cards[] = ['label' => 'absences:dashboard.approvals', 'value' => (string) $this->app->make(Absences::class)->pendingFor($user)->count(), 'href' => route('absences.approvals.index', absolute: false)];
            }

            return $cards;
        });
    }
}
