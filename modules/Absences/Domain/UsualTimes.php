<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Audit\AuditLog;
use App\I18n\Formats;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Timesheets\Contracts\WorkedTime;

/**
 * The public holidays and the usual week that count for everybody, each from a day on (S-1788). Hours
 * somebody already handed in, and locked months, keep the days they were measured by.
 */
final class UsualTimes
{
    public function __construct(
        private readonly WorkCalendar $calendar,
        private readonly WorkingTimes $times,
        private readonly WorkedTime $worked,
        private readonly Settings $settings,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly Formats $formats,
    ) {}

    /** The first day a change of the holidays can count from; null when every day is free. */
    public function earliestRegion(?User $person = null): ?string
    {
        return $this->after($this->withRegion($person));
    }

    /** The first day the usual week can count from, for a week that begins on that day. */
    public function earliestWeek(string $from): ?string
    {
        return $this->after($this->withoutOwnTime($from));
    }

    /** Whether something was already counted by the holidays, so that others need a first day. */
    public function regionNeedsDay(?User $person = null): bool
    {
        $ids = $this->withRegion($person);

        return RegionChange::query()->where('user_id', $person?->id)->exists()
            || $this->after($ids) !== null
            || AbsenceRequest::query()->whereIn('user_id', $ids)->whereIn('status', AbsenceRequest::LIVE)->exists()
            || WorkingTime::query()->whereIn('user_id', $ids)->whereDate('valid_from', '<=', $this->calendar->today())->exists()
            || UsualWeek::query()->whereDate('valid_from', '<=', $this->calendar->today())->exists();
    }

    /**
     * Other public holidays for the company, or for one person (null: those of the company).
     *
     * @return array<string, array{was: int, now: int}> half days of the absences that were counted anew
     *
     * @throws ValidationException
     */
    public function setRegion(?User $person, ?string $region, ?string $from, User $actor): array
    {
        return DB::transaction(function () use ($person, $region, $from, $actor): array {
            $this->tenant->current()->newQuery()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $row = $person === null ? null : UserRegion::query()->where('user_id', $person->id)->first();
            $before = $person === null ? $this->calendar->region() : $row?->region;
            if ($region === $before) {
                return [];
            }
            $newest = RegionChange::query()->where('user_id', $person?->id)->orderByDesc('valid_from')->first();
            if ($from === null) {
                if ($this->regionNeedsDay($person)) {
                    throw ValidationException::withMessages(['region_from' => __('absences:errors.region_from')]);
                }
            } else {
                $this->notBefore($from, $this->earliestRegion($person), 'region_from');
                if ($newest !== null && $from < $newest->valid_from->toDateString()) {
                    throw ValidationException::withMessages(['region_from' => __('absences:errors.region_order')]);
                }
                if ($newest?->valid_from->toDateString() !== $from) {
                    RegionChange::query()->create(['user_id' => $person?->id, 'valid_from' => $from, 'region_before' => $before, 'created_by' => $actor->id]);
                } elseif ($newest->region_before === $region) {
                    // Back to what was before: the change never happened.
                    $newest->delete();
                }
            }
            if ($person === null) {
                $this->settings->save('absences', ['region' => $region], $actor, only: true, from: $from);
            } elseif ($region === null) {
                $row?->delete();
            } else {
                UserRegion::query()->updateOrCreate(['user_id' => $person->id], ['region' => $region]);
            }
            $recounted = $this->recount($person === null ? null : [$person->id], $from ?? '2000-01-01', $actor);
            $this->audit->record('absences.region.set', $person, ['region' => $region, 'was' => $before, 'from' => $from, 'recounted' => $recounted], $actor);

            return $recounted;
        }, 3);
    }

    /** The company moves to another country: a planned change of its holidays is taken back, and those of the old country end today. */
    public function leaveRegion(string $country, User $actor): void
    {
        $today = $this->calendar->today();
        $planned = RegionChange::query()->whereNull('user_id')->whereDate('valid_from', '>', $today)->orderByDesc('valid_from')->get();
        foreach ($planned as $change) {
            $this->setRegion(null, $change->region_before ?? 'none', $change->valid_from->toDateString(), $actor);
        }
        $region = $this->calendar->region();
        if ($region !== 'none' && explode('_', $region)[0] !== strtolower($country)) {
            $this->setRegion(null, 'none', $this->regionNeedsDay() ? max($today, $this->earliestRegion() ?? $today) : null, $actor);
        }
    }

    /**
     * The usual week from a day on; on the same day it replaces what was set.
     *
     * @param  list<int>  $minutes  from Monday to Sunday
     *
     * @throws ValidationException
     */
    public function setWeek(string $from, array $minutes, User $actor): UsualWeek
    {
        return DB::transaction(function () use ($from, $minutes, $actor): UsualWeek {
            $this->tenant->current()->newQuery()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $this->notBefore($from, $this->earliestWeek($from), 'valid_from');
            $row = UsualWeek::query()->whereDate('valid_from', $from)->first() ?? new UsualWeek(['valid_from' => $from]);
            $was = $row->exists ? $row->minutes : null;
            $row->fill(['minutes' => $minutes, 'created_by' => $actor->id])->save();
            $this->audit->record('absences.usual_week.set', $row, ['from' => $from, 'minutes' => $minutes, 'was' => $was, 'recounted' => $this->recount(null, $from, $actor)], $actor);

            return $row;
        }, 3);
    }

    /** A usual week set by mistake; one that hours were handed in for stays. */
    public function dropWeek(UsualWeek $week, User $actor): void
    {
        DB::transaction(function () use ($week, $actor): void {
            $this->tenant->current()->newQuery()->whereKey($this->tenant->id())->lockForUpdate()->first();
            $from = $week->valid_from->toDateString();
            $this->notBefore($from, $this->earliestWeek($from), 'valid_from');
            $week->delete();
            $this->audit->record('absences.usual_week.removed', $week, ['from' => $from, 'minutes' => $week->minutes, 'recounted' => $this->recount(null, $from, $actor)], $actor);
        }, 3);
    }

    /**
     * The absences of everybody, or of these people, from a day on, in the days they work now.
     *
     * @param  list<string>|null  $userIds
     * @return array<string, array{was: int, now: int}>
     */
    private function recount(?array $userIds, string $from, User $actor): array
    {
        $ids = AbsenceRequest::query()->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds ?? []))->whereIn('status', AbsenceRequest::LIVE)->whereDate('end_date', '>=', $from)->distinct()->orderBy('user_id')->pluck('user_id');
        $changed = [];
        foreach (User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get() as $user) {
            $changed += $this->times->recount($user, $from, $actor);
        }

        return $changed;
    }

    private function notBefore(string $from, ?string $earliest, string $field): void
    {
        if ($earliest !== null && $from < $earliest) {
            throw ValidationException::withMessages([$field => __('absences:errors.settled', ['date' => $this->formats->current()->day($earliest)])]);
        }
    }

    /** @param  list<string>  $userIds */
    private function after(array $userIds): ?string
    {
        $settled = $this->worked->settledUntil($userIds);

        return $settled === null ? null : CarbonImmutable::parse($settled, 'UTC')->addDay()->toDateString();
    }

    /** @return list<string> the person, or everybody who has or had the holidays of the company */
    private function withRegion(?User $person): array
    {
        if ($person !== null) {
            return [$person->id];
        }
        $own = UserRegion::query()->whereNotIn('user_id', RegionChange::query()->whereNotNull('user_id')->select('user_id'))->select('user_id');

        return array_values(User::query()->whereNotIn('id', $own)->get('id')->map(fn (User $u): string => $u->id)->all());
    }

    /** @return list<string> everybody whose own working time does not count yet on the day */
    private function withoutOwnTime(string $from): array
    {
        $own = WorkingTime::query()->whereDate('valid_from', '<=', $from)->select('user_id');

        return array_values(User::query()->whereNotIn('id', $own)->get('id')->map(fn (User $u): string => $u->id)->all());
    }
}
