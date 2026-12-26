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
 * @phpstan-type Row array{id: string, name: string, carried: int, carries: int, waiting: int, done: bool}
 */
final class CarryOver
{
    public function __construct(private readonly Absences $absences, private readonly Settings $settings, private readonly AuditLog $audit) {}

    /**
     * In half days: what is carried now, what would be, and what waits. "done": the carry-over ran for the person
     * and nobody entered another number by hand since.
     *
     * @return list<Row>
     */
    public function preview(int $year): array
    {
        return $this->rows($this->people()->get(), $year);
    }

    /** @param list<string>|null $only these people; null for everybody */
    public function run(int $year, ?array $only, User $actor): void
    {
        DB::transaction(function () use ($year, $only, $actor): void {
            $people = $this->people()->when($only !== null, fn (Builder $q) => $q->whereIn('id', $only ?? []))->lockForUpdate()->get();
            if ($only !== null && $people->count() !== count(array_unique($only))) {
                throw ValidationException::withMessages(['people' => __('absences:errors.carry_person')]);
            }
            $ids = array_values($people->map(fn (User $u): string => $u->id)->all());
            $now = $this->absences->balances($ids, $year);
            $people = $people->keyBy('id');
            foreach ($this->rows($people, $year) as $row) {
                $new = ! $row['done'] && $row['carries'] + $row['waiting'] > 0;
                if ($row['carries'] === $row['carried'] && ! $new) {
                    continue;
                }
                Allowance::query()->updateOrCreate(['user_id' => $row['id'], 'year' => $year], ['halves' => $now[$row['id']]['entitled'], 'carried_halves' => $row['carries'], 'carried_over' => true]);
                $this->audit->record('absences.allowance.carried', $people->get($row['id']), ['year' => $year, 'carried_halves' => $row['carries'], 'was' => $row['carried'], ...($row['waiting'] > 0 ? ['waiting_halves' => $row['waiting']] : [])], $actor);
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
     * @return list<Row>
     */
    private function rows(Collection $people, int $year): array
    {
        $before = $this->absences->balances(array_values($people->map(fn (User $u): string => $u->id)->all()), $year - 1);
        $allowances = Allowance::query()->where('year', $year)->get()->keyBy('user_id');
        $cap = $this->settings->get('absences.carry_cap');
        $rows = [];
        foreach ($people as $person) {
            $left = max(0, $before[$person->id]['left']);
            $now = $allowances->get($person->id);
            $rows[] = ['id' => $person->id, 'name' => $person->name, 'carried' => $now->carried_halves ?? 0, 'carries' => is_int($cap) ? min($left, $cap * 2) : $left, 'waiting' => $before[$person->id]['requested'], 'done' => $now->carried_over ?? false];
        }

        return $rows;
    }
}
