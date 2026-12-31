<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\LateBookings;
use Modules\Projects\Contracts\PeopleMinutes;
use Modules\Timesheets\Contracts\BookingRoles;
use Modules\Timesheets\Contracts\PeoplePrivacy;
use Modules\Timesheets\Contracts\TeamHours;
use Modules\Timesheets\Contracts\WorkedTime;

/**
 * Booked minutes rolled up, whatever the state of the entries; approved
 * minutes per work package (S-0942, S-0944).
 */
final class EntryTotals implements ApprovedMinutes, BookedTime, LateBookings, PeopleMinutes, WorkedTime
{
    public function minutesByDay(string $userId, string $from, string $to): array
    {
        $days = [];
        $rows = TimeEntry::query()->where('user_id', $userId)->where('work_date', '>=', $from)->where('work_date', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString())
            ->select('work_date')->selectRaw('sum(duration_minutes) as minutes')->groupBy('work_date')->toBase()->get();
        foreach ($rows as $row) {
            if (is_string($row->work_date ?? null) && is_numeric($row->minutes ?? null)) {
                // The day only, whatever the database adds to a date column.
                $days[substr($row->work_date, 0, 10)] = (int) $row->minutes;
            }
        }

        return $days;
    }

    public function settledUntil(array $userIds): ?string
    {
        $entry = TimeEntry::query()->whereIn('user_id', $userIds)->whereIn('status', ['submitted', 'approved'])->orderByDesc('work_date')->first()?->work_date->toDateString();
        $month = TimePeriod::query()->where('locked', true)->orderByDesc('month')->first()?->month;
        $locked = $month === null ? null : CarbonImmutable::parse("{$month}-01", 'UTC')->endOfMonth()->toDateString();

        return $entry === null || $locked === null ? $entry ?? $locked : max($entry, $locked);
    }

    public function byWorkPackage(string|array $projectIds, ?string $from = null, ?string $to = null): array
    {
        $totals = [];
        // Per work package and the contract the time was booked on (P-4).
        $rows = ApprovedEntries::within(TimeEntry::query()->whereIn('project_id', (array) $projectIds)->where('status', 'approved'), $from, $to)->select(['work_package_id', 'contract_id'])
            ->selectRaw('sum(duration_minutes) as minutes, sum(billable_minutes) as billable')->groupBy('work_package_id', 'contract_id')->toBase()->get();
        foreach ($rows as $row) {
            // Whole minutes; some databases hand sums back as strings.
            if (is_string($row->work_package_id ?? null) && is_numeric($row->minutes ?? null) && is_numeric($row->billable ?? null)) {
                $total = $totals[$row->work_package_id] ?? ['minutes' => 0, 'billable_minutes' => 0, 'contracts' => []];
                $total['minutes'] += (int) $row->minutes;
                $total['billable_minutes'] += (int) $row->billable;
                if (is_string($row->contract_id ?? null)) {
                    $total['contracts'][$row->contract_id] = ['minutes' => (int) $row->minutes, 'billable_minutes' => (int) $row->billable];
                }
                $totals[$row->work_package_id] = $total;
            }
        }

        return $totals;
    }

    public function firstDays(array $userIds): array
    {
        $first = [];
        // One look into the index for each person; a grouped question reads every entry of the company.
        foreach (User::query()->whereIn('id', $userIds)->select('id')->selectSub(TimeEntry::query()->whereColumn('user_id', 'users.id')->orderBy('work_date')->limit(1)->select('work_date'), 'day')->toBase()->get() as $row) {
            if (is_string($row->id ?? null) && is_string($row->day ?? null)) {
                $first[$row->id] = substr($row->day, 0, 10);
            }
        }

        return $first;
    }

    public function byPerson(array $projectIds, string $from, string $to): array
    {
        $totals = [];
        $rows = ApprovedEntries::within(TimeEntry::query()->whereIn('project_id', $projectIds), $from, $to)->select(['project_id', 'user_id'])
            ->selectRaw("sum(duration_minutes) as booked, sum(case when status = 'approved' then duration_minutes else 0 end) as approved, sum(case when status = 'approved' then billable_minutes else 0 end) as billable")
            ->groupBy('project_id', 'user_id')->orderBy('user_id')->toBase()->get();
        foreach ($rows as $row) {
            // Whole minutes; some databases hand sums back as strings.
            if (is_string($row->project_id ?? null) && is_string($row->user_id ?? null) && is_numeric($row->booked ?? null) && is_numeric($row->approved ?? null) && is_numeric($row->billable ?? null)) {
                $totals[$row->project_id][$row->user_id] = ['booked' => (int) $row->booked, 'approved' => (int) $row->approved, 'billable' => (int) $row->billable];
            }
        }

        return $totals;
    }

    public function shownTo(User $viewer, array $userIds): array
    {
        $privacy = app(PeoplePrivacy::class);
        $people = User::query()->whereIn('id', $userIds)->get()->filter(fn (User $person): bool => $privacy->mayLook($viewer, $person));
        $people->each(fn (User $person) => $privacy->looked($viewer, $person));

        return array_values($people->map(fn (User $person): string => $person->id)->all());
    }

    public function withoutWorkingTime(array $userIds, string $day): array
    {
        // Four weeks, so that holidays and absences do not hide everything.
        $days = app(TeamHours::class)->days($userIds, $day, CarbonImmutable::parse($day, 'UTC')->addDays(27)->toDateString()) ?? [];

        return array_values(array_filter($userIds, fn (string $id): bool => array_any($days[$id] ?? [], fn (array $one): bool => $one['assumed'])));
    }

    public function byRole(array $contractIds, ?string $from, ?string $to): array
    {
        $rows = TimeEntry::query()->whereIn('contract_id', $contractIds)->where('status', 'approved')->where('work_date', '>=', max($from ?? '', ApprovedEntries::FIRST_DAY))
            ->when($to !== null, fn (Builder $q) => $q->where('work_date', '<', CarbonImmutable::parse($to ?? '', 'UTC')->addDay()->toDateString()))
            ->select(['contract_id', 'job_role_id', 'project_id'])->selectRaw("case when job_role_id is null then user_id else '' end as person, sum(duration_minutes) as minutes")
            ->groupBy('contract_id', 'job_role_id', 'project_id')->groupByRaw("case when job_role_id is null then user_id else '' end")->toBase()->get();
        $main = [];
        $totals = [];
        foreach ($rows as $row) {
            if (! is_string($row->contract_id ?? null) || ! is_string($row->project_id ?? null) || ! is_string($row->person ?? null) || ! is_numeric($row->minutes ?? null)) {
                continue;
            }
            $role = is_string($row->job_role_id ?? null) ? $row->job_role_id
                : $main["{$row->person}|{$row->project_id}"] ??= app(BookingRoles::class)->first($row->person, $row->project_id) ?? '';
            $totals[$row->contract_id][$role] = ($totals[$row->contract_id][$role] ?? 0) + (int) $row->minutes;
        }

        return $totals;
    }

    public function openByContract(array $contractIds, string $from, string $to): array
    {
        $open = [];
        $rows = TimeEntry::query()->whereIn('contract_id', $contractIds)->where('status', '!=', 'approved')
            ->where('work_date', '>=', max($from, ApprovedEntries::FIRST_DAY))->where('work_date', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString())
            ->select('contract_id')->selectRaw('sum(duration_minutes) as minutes')->groupBy('contract_id')->toBase()->get();
        foreach ($rows as $row) {
            if (is_string($row->contract_id ?? null) && is_numeric($row->minutes ?? null)) {
                $open[$row->contract_id] = (int) $row->minutes;
            }
        }

        return $open;
    }

    public function approvedInPeriod(string $projectId, string $from, string $to): int
    {
        // The rules of byWorkPackage(): approved entries, corrections included; a correction has the work date of its entry.
        return $this->inPeriod($projectId, $from, $to, true);
    }

    public function openInPeriod(string $projectId, string $from, string $to): int
    {
        // As ApprovedEntries::openCount() counts them: every state but approved; plain comparisons keep the index in use.
        return TimeEntry::query()->where('project_id', $projectId)->where('status', '!=', 'approved')
            ->where('work_date', '>=', $from)->where('work_date', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString())->count();
    }

    public function minutesByProject(array $projectIds): array
    {
        return $this->sum('project_id', $projectIds);
    }

    public function minutesByProjectInPeriod(string $projectId, string $from, string $to): int
    {
        return $this->inPeriod($projectId, $from, $to, false);
    }

    public function upTo(string $projectId, string $to, CarbonImmutable $closedAt): array
    {
        // Late is what was first entered (created_at, which a merge or an edit keeps) at or after the close (UTC, as it is kept).
        $at = $closedAt->utc()->format('Y-m-d H:i:s');
        $end = CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString();
        // Whole numbers; some databases hand sums back as strings, and a sum of nothing is null.
        $whole = fn (mixed $value): int => is_numeric($value) ? (int) $value : 0;

        // What came to or went from an entry made in time; an entry made late counts as it is now.
        $noted = TimeEntryChange::query()->where('project_id', $projectId)->where('changed_at', '>=', $at)->where('entered_at', '<', $at)->where('work_date', '<', $end)
            ->select(['cell', 'place'])->selectRaw('sum(minutes) as total')->groupBy('cell', 'place')->get();
        $worked = TimeEntry::query()->where('project_id', $projectId)->where('work_date', '<', $end);
        // One query: the late entries by place and job role, and a row without a person with the sum of all entries.
        [$late, $all] = (clone $worked)->where('created_at', '>=', $at)
            ->select(['user_id', 'project_id', 'work_package_id', 'job_role_id', 'work_date'])->selectRaw('count(*) as entries, sum(duration_minutes) as total')->groupBy('user_id', 'project_id', 'work_package_id', 'job_role_id', 'work_date')
            ->unionAll((clone $worked)->selectRaw('null, null, null, null, null, count(*), sum(duration_minutes)')->toBase())->get()->partition(fn (TimeEntry $e): bool => $e->getAttribute('user_id') !== null);

        // Only the rest of a person, a day and a work package is named (S-2041). A note from before that rule finds its
        // place by the job role it was noted with, as far as a later note or a late entry has the same.
        $places = $noted->whereNotNull('place')->mapWithKeys(fn (TimeEntryChange $c): array => [$c->cell => (string) $c->place])->all();
        if ($noted->contains('place', null)) {
            $places += $late->mapWithKeys(fn (TimeEntry $e): array => [TimeEntryChange::cell($e) => TimeEntryChange::place($e)])->all();
        }
        $rest = [];
        foreach ($noted as $note) {
            $place = $note->place ?? $places[$note->cell] ?? $note->cell;
            $rest[$place]['changed'] = ($rest[$place]['changed'] ?? 0) + $whole($note->getAttribute('total'));
        }
        foreach ($late as $entry) {
            $place = TimeEntryChange::place($entry);
            $rest[$place]['late'] = ($rest[$place]['late'] ?? 0) + $whole($entry->getAttribute('total'));
            $rest[$place]['entries'] = ($rest[$place]['entries'] ?? 0) + $whole($entry->getAttribute('entries'));
        }
        $sum = ['late_entries' => 0, 'late_minutes' => 0, 'added_minutes' => 0, 'taken_minutes' => 0];
        foreach ($rest as $of) {
            $minutes = $of['late'] ?? 0;
            $changed = $of['changed'] ?? 0;
            // Late time in the place of time that went, or the other way round, is one change: the difference.
            if ($minutes * $changed < 0) {
                $changed += $minutes;
                $minutes = 0;
            }
            $sum['late_entries'] += $minutes === 0 ? 0 : $of['entries'] ?? 0;
            $sum['late_minutes'] += $minutes;
            $sum['added_minutes'] += max(0, $changed);
            $sum['taken_minutes'] += max(0, -$changed);
        }

        return [
            'booked_minutes' => $whole($all->first()?->getAttribute('total')), ...$sum,
            'known_from' => TimeEntryChange::query()->whereNull('project_id')->first()?->changed_at->toImmutable(),
        ];
    }

    /** One sum, no models; plain comparisons keep the index on project and date in use, both days included. */
    private function inPeriod(string $projectId, string $from, string $to, bool $approvedOnly): int
    {
        // Whole minutes; some databases hand the sum back as a string.
        return (int) TimeEntry::query()->where('project_id', $projectId)->when($approvedOnly, fn ($q) => $q->where('status', 'approved'))
            ->where('work_date', '>=', $from)->where('work_date', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString())->sum('duration_minutes');
    }

    public function minutesByWorkPackage(string $projectId): array
    {
        return $this->sum('work_package_id', [$projectId]);
    }

    /**
     * @param  list<string>  $projectIds
     * @return array<string, int>
     */
    private function sum(string $by, array $projectIds): array
    {
        $totals = [];
        $rows = TimeEntry::query()->whereIn('project_id', $projectIds)->select($by)->selectRaw('sum(duration_minutes) as minutes')->groupBy($by)->toBase()->get();
        foreach ($rows as $row) {
            $owner = $row->{$by} ?? null;
            $minutes = $row->minutes ?? null;
            if (is_string($owner) && is_numeric($minutes)) {
                $totals[$owner] = (int) $minutes;
            }
        }

        return $totals;
    }
}
