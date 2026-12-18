<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * A month, or a few from it, of the people the viewer may see. Others are told "absent", not why.
 */
final class TeamCalendar
{
    /** People shown at once. */
    private const int PEOPLE = 200;

    public function __construct(private readonly Absences $absences, private readonly WorkCalendar $calendar) {}

    /**
     * @return array{more: bool, days: list<array{date: string, weekend: bool}>, people: list<array{id: string, name: string, off: array<string, string>, absences: array<string, list<array{id: string|null, type: string, half: bool, waiting: bool}>>}>}
     */
    public function month(User $viewer, string $month, int $months = 1): array
    {
        $start = CarbonImmutable::parse("{$month}-01", 'UTC');
        [$from, $to] = [$start->toDateString(), $start->addMonths($months - 1)->endOfMonth()->toDateString()];
        $people = $this->absences->visibleTo($viewer)->orderBy('name')->orderBy('id')->limit(self::PEOPLE + 1)->get();
        $more = $people->count() > self::PEOPLE;
        $people = $people->take(self::PEOPLE);
        $ids = array_values($people->map(fn (User $u): string => $u->id)->all());
        $regions = $this->calendar->regions($ids);
        $off = [];
        foreach (array_unique($regions) as $region) {
            $off[$region] = $this->calendar->daysOff($region, $from, $to);
        }
        $rows = [];
        $decidesOn = [];
        foreach (AbsenceDay::query()->with('request')->whereIn('user_id', $ids)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->orderBy('day')->orderBy('id')->get() as $day) {
            $decides = $decidesOn[$day->user_id] ??= $this->absences->mayDecideOn($viewer, $day->user_id);
            $waiting = $day->request->status === 'requested';
            // A request nobody decided on yet is between the person and who decides.
            if ($waiting && $viewer->id !== $day->user_id && ! $decides) {
                continue;
            }
            $rows[$day->user_id][$day->day->toDateString()][] = ['id' => $decides ? $day->request_id : null, 'type' => $this->absences->typeFor($viewer, $day->request, $decides), 'half' => $day->halves === 1, 'waiting' => $waiting];
        }

        return [
            // More people than the page shows.
            'more' => $more,
            'days' => array_map(fn (string $d): array => ['date' => $d, 'weekend' => WorkCalendar::isWeekend($d)], WorkCalendar::dates($from, $to)),
            'people' => array_values($people->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'off' => $off[$regions[$u->id]], 'absences' => $rows[$u->id] ?? []])->all()),
        ];
    }
}
