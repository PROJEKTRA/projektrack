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
            ->map(fn (OwnDashboard $d): array => ['name' => $d->name, 'cards' => array_column($d->cards, 'figure')])->all())];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void
    {
        OwnDashboard::query()->where('owner_id', $person->id)->delete();
        DashboardUse::query()->where('user_id', $person->id)->delete();
    }
}
