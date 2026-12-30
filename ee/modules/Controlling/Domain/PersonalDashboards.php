<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Models\User;
use App\Privacy\PersonalRecords;

/** The dashboards of a person (S-2048): names and cards they chose; no figures. */
final class PersonalDashboards implements PersonalRecords
{
    public function area(): string
    {
        return 'dashboards';
    }

    public function export(User $person): array
    {
        return ['dashboards' => array_values(OwnDashboard::query()->where('owner_id', $person->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (OwnDashboard $d): array => ['name' => $d->name, 'cards' => array_column($d->cards, 'figure')])->all()),
            'report_mails' => array_values(ReportSchedule::query()->where('owner_id', $person->id)->orWhereIn('id', SchedulePerson::query()->select('schedule_id')->where('user_id', $person->id))->orderBy('created_at')->orderBy('id')->get()
                ->map(fn (ReportSchedule $s): array => ['report' => $s->report, 'every' => $s->every, 'at' => $s->at_time, 'own' => $s->owner_id === $person->id])->all())];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void
    {
        // A shared one stays for the others (S-1922); who manages the settings can take it over or remove it.
        OwnDashboard::query()->where('owner_id', $person->id)->whereNotIn('id', DashboardShare::query()->select('dashboard_id'))->delete();
        DashboardShare::query()->where('user_id', $person->id)->delete();
        DashboardUse::query()->where('user_id', $person->id)->delete();
        // A schedule others still get waits for somebody to take it over (S-1924).
        ReportDelivery::query()->where('user_id', $person->id)->delete();
        SchedulePerson::query()->where('user_id', $person->id)->delete();
        ReportSchedule::query()->where('owner_id', $person->id)->whereNotIn('id', SchedulePerson::query()->select('schedule_id'))->delete();
    }
}
