<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Planning\Domain;

use App\I18n\Week;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Projects\Domain\ProjectMember;
use Modules\Timesheets\Contracts\PeoplePrivacy;

/**
 * Reads allocations for who may see the plan of their projects (S-1926). The days of a person and the weeks with too
 * much are there only for who may see figures of this person.
 *
 * @phpstan-import-type Weeks from Spread
 *
 * @phpstan-type Row array{id: string, version: int, project_id: string, work_package: array{id: string, code: string, name: string}, person: array{id: string, name: string, left: bool, member: bool}|null, start_date: string, end_date: string, minutes: int, minutes_per_week: int|null, tentative: bool, open_minutes: int, open_from: string|null, days?: array<string, int>, weeks_over?: list<array{from: string, to: string, over_minutes: int}>}
 */
final readonly class PlanView
{
    public const int LIMIT = 500;

    /** Weeks from the current one on in which too much is looked for. */
    private const int WEEKS = 53;

    public function __construct(private Allocations $allocations, private Spread $spread, private Load $load, private PeoplePrivacy $privacy, private TenantContext $tenant) {}

    /**
     * @param  list<string>  $projectIds
     * @param  array{user?: string|null, from?: string|null, to?: string|null}  $of
     * @return array{data: list<Row>, more: bool}
     */
    public function of(array $projectIds, User $viewer, array $of = []): array
    {
        $rows = Allocation::query()->whereIn('project_id', $projectIds)->with(['user', 'package'])
            ->when($of['user'] ?? null, fn (Builder $q, string $id) => $q->where('user_id', $id))
            ->when($of['from'] ?? null, fn (Builder $q, string $day) => $q->whereDate('end_date', '>=', $day))
            ->when($of['to'] ?? null, fn (Builder $q, string $day) => $q->whereDate('start_date', '<=', $day))
            ->orderBy('start_date')->orderBy('id')->limit(self::LIMIT + 1)->get();
        $more = $rows->count() > self::LIMIT;
        $rows = $rows->take(self::LIMIT);

        $people = [];
        foreach ($rows as $row) {
            if ($row->user !== null) {
                $people[$row->user->id] = $row->user;
            }
        }
        $seen = array_filter($people, fn (User $person): bool => $person->deactivated_at === null && $this->privacy->mayLook($viewer, $person));
        $this->privacy->looked($viewer, ...array_values($seen));
        $week = Week::first(CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC'));
        $load = $seen === [] ? [] : $this->load->of(array_keys($seen), $week->toDateString(), $week->addWeeks(self::WEEKS)->subDay()->toDateString(), $viewer);
        $members = $this->members($projectIds);

        // Only the days that are given out, and never as models: 500 plans over a year have 130,000 of them.
        $days = [];
        foreach (AllocationDay::query()->whereIn('allocation_id', $rows->filter(fn (Allocation $row): bool => isset($seen[$row->user_id ?? '']))->modelKeys())->orderBy('day')->toBase()->select(['allocation_id', 'day', 'minutes'])->cursor() as $day) {
            if (is_string($day->allocation_id ?? null) && is_string($day->day ?? null) && is_numeric($day->minutes ?? null)) {
                $days[$day->allocation_id][substr($day->day, 0, 10)] = (int) $day->minutes;
            }
        }
        $left = $rows->filter(fn (Allocation $row): bool => $row->user?->deactivated_at !== null || $row->user === null);
        $weeks = $left->isEmpty() ? [] : $this->spread->weeks($left->min(fn (Allocation $row): string => $row->start_date->toDateString()) ?? '', $left->max(fn (Allocation $row): string => $row->end_date->toDateString()) ?? '');

        $data = [];
        foreach ($rows as $row) {
            $data[] = $this->row($row, isset($members[$row->project_id][$row->user_id ?? '']), $days[$row->id] ?? [], $load[$row->user_id ?? '']['weeks'] ?? null, $weeks);
        }

        return ['data' => $data, 'more' => $more];
    }

    /**
     * @param  array<string, int>  $days
     * @param  list<array{from: string, to: string, available: int|null, planned: int}>|null  $weeks  null where the viewer may not see figures of the person
     * @param  Weeks  $company
     * @return Row
     */
    private function row(Allocation $allocation, bool $member, array $days, ?array $weeks, array $company): array
    {
        $person = $allocation->user;
        $left = $this->allocations->doneUntil($allocation);
        $open = $this->allocations->open($allocation, $company);
        $row = [
            'id' => $allocation->id, 'version' => $allocation->lock_version, 'project_id' => $allocation->project_id, 'work_package' => ['id' => $allocation->work_package_id, 'code' => $allocation->package->wbs_code, 'name' => $allocation->package->name],
            'person' => $person === null ? null : ['id' => $person->id, 'name' => $person->name, 'left' => $left !== null, 'member' => $member],
            'start_date' => $allocation->start_date->toDateString(), 'end_date' => $allocation->end_date->toDateString(), 'minutes' => $allocation->minutes, 'minutes_per_week' => $allocation->minutes_per_week, 'tentative' => $allocation->tentative,
            'open_minutes' => array_sum($open), 'open_from' => $open === [] ? null : ($left === null || $left === '' ? $allocation->start_date->toDateString() : max($allocation->start_date->toDateString(), CarbonImmutable::parse($left, 'UTC')->addDay()->toDateString())),
        ];
        if ($weeks === null) {
            return $row;
        }
        $over = [];
        foreach ($weeks as $week) {
            // Only weeks in which this allocation has hours itself.
            if ($week['available'] !== null && $week['planned'] > $week['available'] && array_any(array_keys($days), fn (string $day): bool => $day >= $week['from'] && $day <= $week['to'])) {
                $over[] = ['from' => $week['from'], 'to' => $week['to'], 'over_minutes' => $week['planned'] - $week['available']];
            }
        }

        return [...$row, 'days' => $days, 'weeks_over' => $over];
    }

    /**
     * @param  list<string>  $projectIds
     * @return array<string, array<string, true>> project => people who are in it now or later
     */
    private function members(array $projectIds): array
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        $members = [];
        foreach (ProjectMember::query()->whereIn('project_id', $projectIds)->where(fn ($q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $today))->get(['project_id', 'user_id']) as $member) {
            $members[$member->project_id][$member->user_id] = true;
        }

        return $members;
    }
}
