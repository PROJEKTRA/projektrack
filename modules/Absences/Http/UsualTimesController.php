<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Absences\Domain\Holidays;
use Modules\Absences\Domain\RegionChange;
use Modules\Absences\Domain\UsualTimes;
use Modules\Absences\Domain\UsualWeek;
use Modules\Absences\Domain\WorkCalendar;

/** The public holidays and the usual working week of the company, a step of the setup (S-1788). */
class UsualTimesController extends Controller
{
    public function index(UsualTimes $usual, WorkCalendar $calendar, TenantContext $tenant): Response
    {
        $today = $calendar->today();
        $region = $calendar->region();
        $country = strtolower($tenant->current()->country_code);
        $offered = array_values(array_filter(Holidays::REGIONS, fn (string $r): bool => $r === $region || explode('_', $r)[0] === $country));

        $state = self::state($calendar);

        return Inertia::render('Absences::UsualTimes', [
            'region' => $state['region'],
            'regionChanges' => $state['region_changes'],
            'weeks' => $state['weeks'],
            // A country without a calendar offers "none" alone, and the page says so.
            'known' => array_any($offered, fn (string $r): bool => explode('_', $r)[0] === $country),
            'regions' => array_map(fn (string $r): array => ['value' => $r, 'next' => self::next($r, $today)], ['none', ...array_values(array_diff($offered, ['none']))]),
            'needsDay' => $usual->regionNeedsDay(),
            // A new week counts best from a Monday, a day hours were not handed in for yet.
            'suggested' => [
                'region' => self::monday(max($today, $usual->earliestRegion() ?? $today)),
                'week' => self::monday(max($today, $usual->earliestWeek($today) ?? $today)),
            ],
        ]);
    }

    public function region(Request $request, UsualTimes $usual): RedirectResponse
    {
        self::setRegion($request, $this->currentUser($request), $usual);

        return $this->saved();
    }

    public function week(Request $request, UsualTimes $usual): RedirectResponse
    {
        self::setWeek($request, $this->currentUser($request), $usual);

        return $this->saved();
    }

    public function destroy(Request $request, string $week, UsualTimes $usual): RedirectResponse
    {
        $usual->dropWeek(UsualWeek::query()->findOrFail($week), $this->currentUser($request));

        return $this->saved();
    }

    /** @return array{region: string, region_changes: list<array{from: string, before: string|null}>, weeks: list<array{id: string, valid_from: string, minutes: list<int>}>} shared with the API */
    public static function state(WorkCalendar $calendar): array
    {
        return [
            'region' => $calendar->region(),
            'region_changes' => array_values(RegionChange::query()->whereNull('user_id')->orderBy('valid_from')->get()->map(fn (RegionChange $c): array => ['from' => $c->valid_from->toDateString(), 'before' => $c->region_before])->all()),
            'weeks' => array_values(UsualWeek::query()->orderBy('valid_from')->get()->map(fn (UsualWeek $w): array => ['id' => $w->id, 'valid_from' => $w->valid_from->toDateString(), 'minutes' => $w->minutes])->all()),
        ];
    }

    public static function setRegion(Request $request, User $actor, UsualTimes $usual): void
    {
        $request->validate(['region' => ['required', Rule::in(Holidays::REGIONS)], 'region_from' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01']]);
        $usual->setRegion(null, $request->string('region')->toString(), $request->filled('region_from') ? $request->string('region_from')->toString() : null, $actor);
    }

    public static function setWeek(Request $request, User $actor, UsualTimes $usual): UsualWeek
    {
        /** @var array{valid_from: string, minutes: list<int|string>} $data */
        $data = Validator::make($request->all(), ['valid_from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'], 'minutes' => ['required', 'list', 'size:7'], 'minutes.*' => ['required', 'integer', 'between:0,1440']])->validate();
        $minutes = array_map(fn (int|string $m): int => (int) $m, $data['minutes']);
        if (array_sum($minutes) === 0) {
            throw ValidationException::withMessages(['minutes' => __('absences:errors.week_empty')]);
        }

        return $usual->setWeek($data['valid_from'], $minutes, $actor);
    }

    private function saved(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('absences:toast.saved')]);

        return to_route('absences.usual.index');
    }

    /** @return list<array{date: string, name: string}> the next three holidays */
    private static function next(string $region, string $today): array
    {
        $year = (int) substr($today, 0, 4);
        $days = array_filter([...Holidays::of($region, $year), ...Holidays::of($region, $year + 1)], fn (string $date): bool => $date >= $today, ARRAY_FILTER_USE_KEY);
        $next = [];
        foreach (array_slice($days, 0, 3) as $date => $key) {
            $next[] = ['date' => (string) $date, 'name' => (string) __('absences:holiday.'.$key)];
        }

        return $next;
    }

    private static function monday(string $day): string
    {
        $date = CarbonImmutable::parse($day, 'UTC');

        return ($date->isMonday() ? $date : $date->next(CarbonImmutable::MONDAY))->toDateString();
    }
}
