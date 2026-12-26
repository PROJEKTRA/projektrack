<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vacation left of the year before goes into a year, up to the limit of the company (PRD-US-06). Days in a request
 * nobody decided on stay out and are named, so that they can follow when the request is refused (S-1846).
 *
 * @phpstan-type Row array{id: string, name: string, carried: int, carries: int, waiting: int, done: bool, known: bool, by_hand: bool, came: string|null, overdrawn: int, minutes?: array<string, int>, day_minutes?: int}
 */
final class CarryOver
{
    /** Parts of a day the hours of a year may lose by rounding: far less than half a minute of any day. */
    private const int ROUNDING = 15;

    public function __construct(private readonly Absences $absences, private readonly Settings $settings, private readonly AuditLog $audit, private readonly WorkCalendar $calendar) {}

    /**
     * In half days, with the minutes beside them when there are hours: what is carried now, what would be, and what waits. "done": the carry-over ran for the person
     * and nobody entered another number by hand since. "known": there is a year before to carry from; without it the
     * person came later and stays as they are. "by_hand": a number a run for everybody replaces. "came": the day the
     * person was added in the year before, when nobody said how much vacation they had there. "overdrawn": taken beyond it.
     *
     * @return list<Row>
     */
    public function preview(int $year): array
    {
        $rows = $this->rows($this->people()->get(), $year);
        $figures = [];
        foreach ($rows as $row) {
            $figures[$row['id']] = ['carried' => $row['carried'], 'carries' => $row['carries'], 'waiting' => $row['waiting'], 'overdrawn' => $row['overdrawn']];
        }
        $lengths = $this->absences->lengths($figures);

        return array_map(function (array $row) use ($figures, $lengths): array {
            [$id, $halves] = [$row['id'], fn (int $p): int => DayParts::split($p, $lengths[$row['id']] ?? 2)[0]];

            return [...$row, 'carried' => $halves($row['carried']), 'carries' => $halves($row['carries']), 'waiting' => $halves($row['waiting']), 'overdrawn' => $halves($row['overdrawn']), ...Absences::hoursBeside($figures[$id], $lengths[$id] ?? null)];
        }, $rows);
    }

    /** Before December of the year before nobody knows what will be left. */
    public function open(int $year): bool
    {
        $today = $this->calendar->today();

        return $year <= (int) substr($today, 0, 4) + (substr($today, 5, 2) === '12' ? 1 : 0);
    }

    /** Whether the year before still runs, so days of it can still be asked for. */
    public function early(int $year): bool
    {
        return $year > (int) substr($this->calendar->today(), 0, 4);
    }

    /** @param list<string>|null $only these people; null for everybody */
    public function run(int $year, ?array $only, User $actor): void
    {
        if (! $this->open($year)) {
            throw ValidationException::withMessages(['year' => __('absences:errors.carry_early')]);
        }
        DB::transaction(function () use ($year, $only, $actor): void {
            $people = $this->people()->when($only !== null, fn (Builder $q) => $q->whereIn('id', $only ?? []))->lockForUpdate()->get();
            if ($only !== null && $people->count() !== count(array_unique($only))) {
                throw ValidationException::withMessages(['people' => __('absences:errors.carry_person')]);
            }
            $ids = array_values($people->map(fn (User $u): string => $u->id)->all());
            $before = $this->absences->balances($ids, $year - 1);
            $halves = fn (int $parts): int => intdiv($parts, DayParts::HALF);
            $part = fn (string $what, int $parts): array => $parts % DayParts::HALF === 0 ? [] : ["{$what}_part_of_a_day" => sprintf('%.4f', $parts % DayParts::HALF / DayParts::HALF / 2)];
            $entered = Allowance::query()->where('year', $year)->whereIn('user_id', $ids)->get()->keyBy('user_id');
            $people = $people->keyBy('id');
            foreach ($this->rows($people, $year) as $row) {
                // For somebody alone only what the page offers: never over a number entered by hand, nor for who came later.
                if ($only !== null && (! $row['known'] || (! $row['done'] && $entered->has($row['id'])))) {
                    throw ValidationException::withMessages(['people' => __('absences:errors.carry_by_hand', ['name' => $row['name']])]);
                }
                if (! $row['known'] || ($row['done'] && $row['carries'] === $row['carried'])) {
                    continue;
                }
                // The old year keeps its number when the company changes its own; the new year follows the company.
                $last = Allowance::query()->firstOrNew(['user_id' => $row['id'], 'year' => $year - 1], ['carried_halves' => 0]);
                $fixed = $last->halves === null ? ['last_halves' => $before[$row['id']]['entitled']] : [];
                $last->fill(['halves' => $last->halves ?? $before[$row['id']]['entitled']])->save();
                Allowance::query()->updateOrCreate(['user_id' => $row['id'], 'year' => $year], ['carried_halves' => $halves($row['carries']), 'carried_parts' => $row['carries'] % DayParts::HALF, 'carried_over' => true]);
                $this->audit->record('absences.allowance.carried', $people->get($row['id']), ['year' => $year, 'carried_halves' => $halves($row['carries']), 'was' => $halves($row['carried']), ...($row['waiting'] > 0 ? ['waiting_halves' => $halves($row['waiting'])] : []),
                    ...$part('carried', $row['carries']), ...$part('waiting', $row['waiting']), ...$fixed], $actor);
            }
        }, 3);
    }

    /** @return Builder<User> */
    private function people(): Builder
    {
        return User::query()->whereNull('deactivated_at')->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->orderBy('id');
    }

    /**
     * @param  Collection<array-key, User>  $people
     * @return list<Row> in parts of a day
     */
    private function rows(Collection $people, int $year): array
    {
        $before = $this->absences->parts(array_values($people->map(fn (User $u): string => $u->id)->all()), $year - 1, whole: true);
        $allowances = Allowance::query()->where('year', $year)->get()->keyBy('user_id');
        $last = Allowance::query()->where('year', $year - 1)->whereNotNull('halves')->get()->keyBy('user_id');
        $cap = $this->settings->get('absences.carry_cap');
        $rows = [];
        foreach ($people as $person) {
            $was = $before[$person->id];
            $came = $last->has($person->id) ? null : ($person->created_at === null ? null : $this->calendar->dayOf($person->created_at));
            $known = $came === null || $came < "{$year}-01-01";
            // With a limit on earning, days nobody earned are not left either.
            $left = $known ? max(0, min($was['left'], $was['available'] ?? $was['left'])) : 0;
            // Hours that add up to half a day can miss it by the rounding of each.
            $left += ($short = -$left % DayParts::HALF + DayParts::HALF) <= self::ROUNDING ? $short : 0;
            $now = $allowances->get($person->id);
            $carried = ($now->carried_halves ?? 0) * DayParts::HALF + ($now->carried_parts ?? 0);
            $done = $now->carried_over ?? false;
            // A limit lowered later takes nothing back from who was in the run.
            $most = is_int($cap) ? $cap * 2 * DayParts::HALF : 0;
            $carries = is_int($cap) ? min($left, $done ? max($most, $carried) : $most) : $left;
            $rows[] = [
                'id' => $person->id, 'name' => $person->name, 'carried' => $carried, 'carries' => $carries, 'waiting' => $was['requested'], 'done' => $done, 'known' => $known,
                'by_hand' => $known && ! $done && $carried > 0 && $carried !== $carries,
                'came' => $known && $came !== null && $came >= ($year - 1).'-01-01' ? $came : null,
                'overdrawn' => $known ? max(0, -$was['left']) : 0,
            ];
        }

        return $rows;
    }
}
